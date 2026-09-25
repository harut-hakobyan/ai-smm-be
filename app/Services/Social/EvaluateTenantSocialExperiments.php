<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialExperiment;
use App\Models\SocialExperimentAssignment;
use App\Models\SocialMediaItem;
use App\Models\SocialPublication;
use App\Models\Tenant;
use Illuminate\Support\Collection;

final class EvaluateTenantSocialExperiments
{
    public function __construct(
        private readonly RecordTenantAgentDecision $decisions,
    ) {}

    /** @return array{evaluated:int,completed:int,running:int} */
    public function evaluateAll(?int $tenantId = null): array
    {
        $query = SocialExperiment::query()
            ->where('status', 'running')
            ->oldest('id');

        if ($tenantId !== null) {
            $query->where('tenant_id', $tenantId);
        }

        $evaluated = 0;
        $completed = 0;
        $running = 0;

        foreach ($query->get() as $experiment) {
            $evaluated++;

            if ($this->evaluate($experiment)) {
                $completed++;
            } else {
                $running++;
            }
        }

        return compact('evaluated', 'completed', 'running');
    }

    public function evaluate(SocialExperiment $experiment): bool
    {
        if ($experiment->status !== 'running') {
            return false;
        }

        $experiment->loadMissing('variants');
        $tenant = Tenant::query()->with('settings')->find($experiment->tenant_id);

        if (! $tenant
            || ($tenant->settings && ! $tenant->settings->agentEnabled('experiments'))
            || $experiment->variants->count() !== 2) {
            return false;
        }

        $variantRows = collect();

        foreach ($experiment->variants as $variant) {
            $assignments = SocialExperimentAssignment::query()
                ->where('tenant_id', $experiment->tenant_id)
                ->where('social_experiment_id', $experiment->id)
                ->where('social_experiment_variant_id', $variant->id)
                ->get();

            $observations = collect();

            foreach ($assignments as $assignment) {
                $publication = $this->publicationFor($assignment);

                if (! $publication
                    || $publication->status !== 'published'
                    || ! is_string($publication->instagram_media_id)
                    || $publication->instagram_media_id === '') {
                    continue;
                }

                if ($assignment->social_publication_id !== $publication->id) {
                    $assignment->forceFill([
                        'social_publication_id' => $publication->id,
                    ])->save();
                }

                $media = SocialMediaItem::query()
                    ->where('tenant_id', $experiment->tenant_id)
                    ->where('platform', 'instagram')
                    ->where('external_id', $publication->instagram_media_id)
                    ->with('latestInsight')
                    ->first();

                $insight = $media?->latestInsight;
                $reach = (int) ($insight?->reach ?? 0);

                if (! $media || ! $insight || $reach <= 0) {
                    continue;
                }

                $snapshot = [
                    'publication_id' => $publication->id,
                    'media_id' => $media->id,
                    'reach' => $reach,
                    'interactions' => (int) ($insight->total_interactions ?? 0),
                    'saved' => (int) ($insight->saved ?? 0),
                    'shares' => (int) ($insight->shares ?? 0),
                    'comments' => (int) ($insight->comments ?? 0),
                    'snapshot_hour' => $insight->snapshot_hour?->toIso8601String(),
                ];

                $assignment->forceFill(['result_snapshot' => $snapshot])->save();
                $observations->push($snapshot);
            }

            $variantRows->push($this->metrics(
                $variant->id,
                $variant->key,
                $variant->label,
                $observations,
                (int) $experiment->min_posts_per_variant,
                (int) $experiment->min_reach_per_variant,
            ));
        }

        $allReady = $variantRows->every(
            static fn (array $row): bool => $row['ready'] === true,
        );

        if (! $allReady) {
            $expired = $experiment->started_at !== null
                && $experiment->started_at->addDays($experiment->max_days)->isPast();

            if (! $expired) {
                return false;
            }

            $summary = [
                'outcome' => 'insufficient_data',
                'confidence' => 'low',
                'observed_leader' => null,
                'observed_lift_percent' => null,
                'variants' => $variantRows->values()->all(),
                'reason' => 'The experiment reached its maximum duration before both variants met the configured sample and reach thresholds.',
                'learning_action' => 'keep_exploring',
            ];

            $this->complete($tenant, $experiment, $summary);

            return true;
        }

        $ranked = $variantRows->sortByDesc('signal_score')->values();
        $leader = $ranked->get(0);
        $runnerUp = $ranked->get(1);

        if (! is_array($leader) || ! is_array($runnerUp)) {
            return false;
        }

        $leaderScore = (float) $leader['signal_score'];
        $runnerScore = (float) $runnerUp['signal_score'];
        $lift = $runnerScore > 0
            ? (($leaderScore - $runnerScore) / $runnerScore) * 100
            : ($leaderScore > 0 ? 100.0 : 0.0);

        if ($lift < 5) {
            $outcome = 'inconclusive';
            $confidence = 'low';
            $observedLeader = null;
            $reason = 'Both variants performed too similarly to establish a useful directional result.';
        } else {
            $outcome = 'observed_leader';
            $confidence = $this->confidence($variantRows, $lift);
            $observedLeader = [
                'variant_id' => $leader['variant_id'],
                'key' => $leader['key'],
                'label' => $leader['label'],
            ];
            $reason = 'One variant produced a stronger observed organic Instagram reach-quality signal after both variants met the configured evidence thresholds.';
        }

        $summary = [
            'outcome' => $outcome,
            'confidence' => $confidence,
            'observed_leader' => $observedLeader,
            'observed_lift_percent' => round($lift, 2),
            'variants' => $variantRows->values()->all(),
            'reason' => $reason,
            'learning_action' => in_array($confidence, ['medium', 'high'], true)
                ? 'use_as_experimental_evidence'
                : 'keep_exploring',
        ];

        $this->complete($tenant, $experiment, $summary);

        return true;
    }

    private function publicationFor(SocialExperimentAssignment $assignment): ?SocialPublication
    {
        if ($assignment->social_publication_id) {
            return SocialPublication::query()
                ->where('tenant_id', $assignment->tenant_id)
                ->whereKey($assignment->social_publication_id)
                ->first();
        }

        return SocialPublication::query()
            ->where('tenant_id', $assignment->tenant_id)
            ->where('locked_draft_id', $assignment->social_content_draft_id)
            ->latest('id')
            ->first();
    }

    /**
     * @param Collection<int,array<string,mixed>> $observations
     * @return array<string,mixed>
     */
    private function metrics(
        int $variantId,
        string $key,
        string $label,
        Collection $observations,
        int $minPosts,
        int $minReach,
    ): array {
        $posts = $observations->count();
        $reach = (int) $observations->sum('reach');
        $interactions = (int) $observations->sum('interactions');
        $saved = (int) $observations->sum('saved');
        $shares = (int) $observations->sum('shares');
        $comments = (int) $observations->sum('comments');

        $averageReach = $posts > 0 ? (int) round($reach / $posts) : 0;
        $engagementRate = $reach > 0 ? ($interactions / $reach) * 100 : 0.0;
        $saveRate = $reach > 0 ? ($saved / $reach) * 100 : 0.0;
        $shareRate = $reach > 0 ? ($shares / $reach) * 100 : 0.0;
        $commentRate = $reach > 0 ? ($comments / $reach) * 100 : 0.0;

        $signalScore = $averageReach * (
            1 + (
                $engagementRate
                + 2 * $saveRate
                + 2 * $shareRate
                + $commentRate
            ) / 100
        );

        return [
            'variant_id' => $variantId,
            'key' => $key,
            'label' => $label,
            'measured_posts' => $posts,
            'total_reach' => $reach,
            'average_reach' => $averageReach,
            'engagement_rate' => round($engagementRate, 3),
            'save_rate' => round($saveRate, 3),
            'share_rate' => round($shareRate, 3),
            'comment_rate' => round($commentRate, 3),
            'signal_score' => round($signalScore, 3),
            'ready' => $posts >= $minPosts && $reach >= $minReach,
        ];
    }

    /** @param Collection<int,array<string,mixed>> $variants */
    private function confidence(Collection $variants, float $lift): string
    {
        $high = $variants->every(
            static fn (array $variant): bool =>
                $variant['measured_posts'] >= 6
                && $variant['total_reach'] >= 3000,
        );

        if ($high && $lift >= 12) {
            return 'high';
        }

        $medium = $variants->every(
            static fn (array $variant): bool =>
                $variant['measured_posts'] >= 4
                && $variant['total_reach'] >= 1000,
        );

        if ($medium && $lift >= 8) {
            return 'medium';
        }

        return 'low';
    }

    /** @param array<string,mixed> $summary */
    private function complete(
        Tenant $tenant,
        SocialExperiment $experiment,
        array $summary,
    ): void {
        $experiment->forceFill([
            'status' => 'completed',
            'completed_at' => now(),
            'result_summary' => $summary,
        ])->save();

        $this->decisions->record(
            tenant: $tenant,
            agent: 'experiment_agent',
            decisionType: 'experiment_result',
            outcome: (string) ($summary['outcome'] ?? 'completed'),
            confidence: (string) ($summary['confidence'] ?? 'low'),
            rationale: (string) ($summary['reason'] ?? 'Experiment completed.'),
            evidence: [
                'experiment_uuid' => $experiment->uuid,
                'dimension' => $experiment->dimension,
                'hypothesis' => $experiment->hypothesis,
                'observed_leader' => $summary['observed_leader'] ?? null,
                'observed_lift_percent' => $summary['observed_lift_percent'] ?? null,
                'variants' => $summary['variants'] ?? [],
            ],
            context: [
                'objective' => $experiment->objective,
                'learning_action' => $summary['learning_action'] ?? null,
            ],
        );
    }
}
