<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialAudienceSignal;
use App\Models\Tenant;
use Illuminate\Support\Collection;

final class BuildTenantAudienceIntelligence
{
    private const DIMENSIONS = [
        'primary_intent',
        'funnel_stage',
        'content_pillar',
        'hook_family',
        'motivation',
        'content_type',
        'locale',
    ];

    /** @return array<string,mixed> */
    public function forPlanner(Tenant $tenant): array
    {
        $settings = $tenant->settings()->first();
        $enabled = $settings?->audience_intelligence_enabled ?? true;

        if (! $enabled) {
            return [
                'enabled' => false,
                'ready' => false,
                'measured_posts' => 0,
                'total_reach' => 0,
                'reliable_patterns' => [],
                'provisional_patterns' => [],
                'rules' => $this->rules(),
            ];
        }

        $days = max(30, min(365, (int) ($settings?->audience_learning_window_days ?? 120)));
        $result = $this->build($tenant, $days);

        return [
            'enabled' => true,
            'ready' => $result['ready'],
            'window_days' => $days,
            'classified_posts' => SocialAudienceSignal::query()
                ->where('tenant_id', $tenant->id)
                ->count(),
            'measured_posts' => $result['measured_posts'],
            'total_reach' => $result['total_reach'],
            'reliable_patterns' => collect($result['patterns'])
                ->whereIn('confidence', ['medium', 'high'])
                ->take(24)
                ->values()
                ->all(),
            'provisional_patterns' => collect($result['patterns'])
                ->where('confidence', 'low')
                ->take(16)
                ->values()
                ->all(),
            'rules' => $this->rules(),
        ];
    }

    /** @return array{ready:bool,measured_posts:int,total_reach:int,patterns:list<array<string,mixed>>} */
    private function build(Tenant $tenant, int $days): array
    {
        $signals = SocialAudienceSignal::query()
            ->with('mediaItem.latestInsight')
            ->where('tenant_id', $tenant->id)
            ->where('analyzed_at', '>=', now()->subDays($days))
            ->latest('analyzed_at')
            ->limit(240)
            ->get();

        $observations = collect();
        $measuredPosts = 0;
        $totalReach = 0;

        foreach ($signals as $signal) {
            $media = $signal->mediaItem;
            $insight = $media?->latestInsight;

            if (! $media || ! $insight) {
                continue;
            }

            $reach = (int) ($insight->reach ?? 0);
            if ($reach <= 0) {
                continue;
            }

            $measuredPosts++;
            $totalReach += $reach;

            foreach (self::DIMENSIONS as $dimension) {
                $value = trim((string) $signal->{$dimension});
                if ($value === '') continue;

                $observations->push([
                    'media_item_id' => $media->id,
                    'dimension' => $dimension,
                    'value' => $value,
                    'reach' => $reach,
                    'interactions' => (int) ($insight->total_interactions ?? 0),
                    'saved' => (int) ($insight->saved ?? 0),
                    'shares' => (int) ($insight->shares ?? 0),
                    'comments' => (int) ($insight->comments ?? 0),
                    'observed_at' => $media->published_at ?? $signal->analyzed_at,
                ]);
            }
        }

        $patterns = $observations
            ->groupBy(static fn (array $row): string => $row['dimension'].'|'.$row['value'])
            ->map(fn (Collection $group): array => $this->pattern($group))
            ->sortByDesc(static fn (array $row): array => [
                $row['confidence'] === 'high' ? 2 : ($row['confidence'] === 'medium' ? 1 : 0),
                $row['signal_score'],
                $row['sample_size'],
            ])
            ->values()
            ->all();

        return [
            'ready' => $measuredPosts >= 8 && $totalReach >= 3000,
            'measured_posts' => $measuredPosts,
            'total_reach' => $totalReach,
            'patterns' => $patterns,
        ];
    }

    /** @return array<string,mixed> */
    private function pattern(Collection $group): array
    {
        $first = $group->first();
        $sample = $group->pluck('media_item_id')->unique()->count();
        $reach = (int) $group->sum('reach');
        $interactions = (int) $group->sum('interactions');
        $saved = (int) $group->sum('saved');
        $shares = (int) $group->sum('shares');
        $comments = (int) $group->sum('comments');

        $averageReach = $sample > 0 ? (int) round($reach / $sample) : 0;
        $engagementRate = $reach > 0 ? round(($interactions / $reach) * 100, 3) : null;
        $saveRate = $reach > 0 ? round(($saved / $reach) * 100, 3) : null;
        $shareRate = $reach > 0 ? round(($shares / $reach) * 100, 3) : null;
        $commentRate = $reach > 0 ? round(($comments / $reach) * 100, 3) : null;

        $signalScore = round($averageReach * (
            1 + (
                (float) ($engagementRate ?? 0)
                + 2 * (float) ($saveRate ?? 0)
                + 2 * (float) ($shareRate ?? 0)
                + (float) ($commentRate ?? 0)
            ) / 100
        ), 2);

        $confidence = $sample >= 8 && $reach >= 3000
            ? 'high'
            : ($sample >= 4 && $reach >= 1000 ? 'medium' : 'low');

        $last = $group->max('observed_at');

        return [
            'dimension' => $first['dimension'],
            'value' => $first['value'],
            'sample_size' => $sample,
            'total_reach' => $reach,
            'average_reach' => $averageReach,
            'average_engagement_rate' => $engagementRate,
            'average_save_rate' => $saveRate,
            'average_share_rate' => $shareRate,
            'average_comment_rate' => $commentRate,
            'signal_score' => $signalScore,
            'confidence' => $confidence,
            'last_observed_at' => $last?->toIso8601String(),
        ];
    }

    /** @return array<string,mixed> */
    private function rules(): array
    {
        return [
            'high_confidence_requires' => 'At least 8 measured posts and 3000 reach for the pattern.',
            'medium_confidence_requires' => 'At least 4 measured posts and 1000 reach for the pattern.',
            'low_confidence_use' => 'Exploration only.',
            'selection_rule' => 'Only medium/high-confidence content-level patterns should materially steer strategy.',
            'scope' => 'Content intent only. Never infer individual identity or demographics.',
        ];
    }
}
