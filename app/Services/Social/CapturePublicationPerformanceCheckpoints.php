<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialCampaignItem;
use App\Models\SocialExperimentAssignment;
use App\Models\SocialMediaInsightSnapshot;
use App\Models\SocialMediaItem;
use App\Models\SocialPublication;
use App\Models\SocialPublicationPerformanceSnapshot;
use App\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

final class CapturePublicationPerformanceCheckpoints
{
    /** @var array<string,int> */
    private const CHECKPOINTS = [
        '1h' => 60,
        '24h' => 1440,
        '72h' => 4320,
        '7d' => 10080,
    ];

    /**
     * @return array{
     *   publications:int,
     *   linked:int,
     *   captured:int,
     *   pending_insights:int,
     *   already_captured:int
     * }
     */
    public function captureForTenant(
        Tenant $tenant,
        int $limit = 100,
    ): array {
        $publications = SocialPublication::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'published')
            ->whereNotNull('published_at')
            ->whereNotNull('instagram_media_id')
            ->with([
                'lockedDraft.generationRun',
                'lockedVisualAsset.generationRun',
                'calendarItem.plan',
            ])
            ->latest('published_at')
            ->limit(max(1, min(500, $limit)))
            ->get();

        $linked = 0;
        $captured = 0;
        $pendingInsights = 0;
        $alreadyCaptured = 0;

        foreach ($publications as $publication) {
            $media = $this->resolveMedia($publication);

            if (! $media) {
                continue;
            }

            $linked++;

            foreach (self::CHECKPOINTS as $checkpoint => $minutes) {
                $targetAt = $publication->published_at?->addMinutes($minutes);

                if (! $targetAt || $targetAt->isFuture()) {
                    continue;
                }

                if (SocialPublicationPerformanceSnapshot::query()
                    ->where('social_publication_id', $publication->id)
                    ->where('checkpoint', $checkpoint)
                    ->exists()) {
                    $alreadyCaptured++;
                    continue;
                }

                $insight = $this->insightNearCheckpoint(
                    $media,
                    (string) $checkpoint,
                    CarbonImmutable::parse($targetAt),
                );

                if (! $insight) {
                    $pendingInsights++;
                    continue;
                }

                $metrics = $this->metrics($insight);
                $previous = SocialPublicationPerformanceSnapshot::query()
                    ->where('social_publication_id', $publication->id)
                    ->where('target_at', '<', $targetAt)
                    ->latest('target_at')
                    ->first();

                SocialPublicationPerformanceSnapshot::query()->updateOrCreate(
                    [
                        'social_publication_id' => $publication->id,
                        'checkpoint' => $checkpoint,
                    ],
                    [
                        'tenant_id' => $tenant->id,
                        'social_media_item_id' => $media->id,
                        'target_at' => $targetAt,
                        'captured_at' => now(),
                        'insight_snapshot_hour' => $insight->snapshot_hour,
                        'age_minutes' => max(
                            0,
                            (int) $publication->published_at->diffInMinutes(
                                $insight->snapshot_hour,
                            ),
                        ),
                        ...$metrics,
                        'delta' => $this->delta($metrics, $previous),
                        'lineage' => $this->lineage($publication),
                    ],
                );

                $captured++;
            }
        }

        return [
            'publications' => $publications->count(),
            'linked' => $linked,
            'captured' => $captured,
            'pending_insights' => $pendingInsights,
            'already_captured' => $alreadyCaptured,
        ];
    }

    private function resolveMedia(
        SocialPublication $publication,
    ): ?SocialMediaItem {
        if ($publication->social_media_item_id) {
            $media = SocialMediaItem::query()
                ->where('tenant_id', $publication->tenant_id)
                ->whereKey($publication->social_media_item_id)
                ->first();

            if ($media) {
                return $media;
            }
        }

        $media = SocialMediaItem::query()
            ->where('tenant_id', $publication->tenant_id)
            ->where('social_connection_id', $publication->social_connection_id)
            ->where('external_id', $publication->instagram_media_id)
            ->first();

        if (! $media) {
            return null;
        }

        $publication->forceFill([
            'social_media_item_id' => $media->id,
        ])->save();

        return $media;
    }

    private function insightNearCheckpoint(
        SocialMediaItem $media,
        string $checkpoint,
        CarbonImmutable $targetAt,
    ): ?SocialMediaInsightSnapshot {
        $lateToleranceMinutes = match ($checkpoint) {
            '1h' => 120,
            '24h' => 180,
            '72h', '7d' => 480,
            default => 180,
        };

        $windowStart = $targetAt->subMinutes(30);
        $windowEnd = $targetAt->addMinutes($lateToleranceMinutes);

        $snapshots = SocialMediaInsightSnapshot::query()
            ->where('social_media_item_id', $media->id)
            ->whereBetween('snapshot_hour', [$windowStart, $windowEnd])
            ->get();

        return $snapshots
            ->sortBy(static fn (SocialMediaInsightSnapshot $snapshot): float =>
                abs($snapshot->snapshot_hour->diffInSeconds($targetAt, false))
            )
            ->first();
    }

    /**
     * @return array{
     *   views:?int,
     *   reach:?int,
     *   likes:?int,
     *   comments:?int,
     *   saved:?int,
     *   shares:?int,
     *   total_interactions:?int,
     *   avg_watch_time_ms:?int,
     *   total_watch_time_ms:?int,
     *   engagement_rate:?float,
     *   save_rate:?float,
     *   share_rate:?float,
     *   signal_score:?float
     * }
     */
    private function metrics(
        SocialMediaInsightSnapshot $insight,
    ): array {
        $reach = $this->integer($insight->reach);
        $interactions = $this->integer($insight->total_interactions);
        $saved = $this->integer($insight->saved);
        $shares = $this->integer($insight->shares);

        $engagementRate = $this->rate($interactions, $reach);
        $saveRate = $this->rate($saved, $reach);
        $shareRate = $this->rate($shares, $reach);

        $signalScore = $reach !== null && $reach > 0
            ? $reach * (
                1 + (
                    ($engagementRate ?? 0)
                    + 2 * ($saveRate ?? 0)
                    + 2 * ($shareRate ?? 0)
                ) / 100
            )
            : null;

        return [
            'views' => $this->integer($insight->views),
            'reach' => $reach,
            'likes' => $this->integer($insight->likes),
            'comments' => $this->integer($insight->comments),
            'saved' => $saved,
            'shares' => $shares,
            'total_interactions' => $interactions,
            'avg_watch_time_ms' => $this->integer($insight->avg_watch_time_ms),
            'total_watch_time_ms' => $this->integer($insight->total_watch_time_ms),
            'engagement_rate' => $engagementRate,
            'save_rate' => $saveRate,
            'share_rate' => $shareRate,
            'signal_score' => $signalScore !== null
                ? round($signalScore, 6)
                : null,
        ];
    }

    /**
     * @param array<string,mixed> $metrics
     * @return array<string,int|float|null>
     */
    private function delta(
        array $metrics,
        ?SocialPublicationPerformanceSnapshot $previous,
    ): array {
        if (! $previous) {
            return [];
        }

        $keys = [
            'views',
            'reach',
            'likes',
            'comments',
            'saved',
            'shares',
            'total_interactions',
            'avg_watch_time_ms',
            'total_watch_time_ms',
            'engagement_rate',
            'save_rate',
            'share_rate',
            'signal_score',
        ];

        $delta = [];

        foreach ($keys as $key) {
            $current = $metrics[$key] ?? null;
            $prior = $previous->{$key};

            $delta[$key] = is_numeric($current) && is_numeric($prior)
                ? round((float) $current - (float) $prior, 6)
                : null;
        }

        return $delta;
    }

    /** @return array<string,mixed> */
    private function lineage(
        SocialPublication $publication,
    ): array {
        $draft = $publication->lockedDraft;
        $visual = $publication->lockedVisualAsset;
        $calendarItem = $publication->calendarItem;
        $source = is_array($draft?->source_snapshot)
            ? $draft->source_snapshot
            : [];

        $campaignItemId = is_numeric($source['campaign_item_id'] ?? null)
            ? (int) $source['campaign_item_id']
            : null;

        $campaignItem = $campaignItemId
            ? SocialCampaignItem::query()
                ->where('tenant_id', $publication->tenant_id)
                ->whereKey($campaignItemId)
                ->with('campaign')
                ->first()
            : null;

        $experiment = SocialExperimentAssignment::query()
            ->where('tenant_id', $publication->tenant_id)
            ->where(function ($query) use ($publication, $draft): void {
                $query->where(
                    'social_publication_id',
                    $publication->id,
                );

                if ($draft) {
                    $query->orWhere(
                        'social_content_draft_id',
                        $draft->id,
                    );
                }
            })
            ->with(['experiment', 'variant'])
            ->latest('id')
            ->first();

        $visualMetadata = is_array($visual?->metadata)
            ? $visual->metadata
            : [];

        return [
            'publication' => [
                'id' => $publication->id,
                'scheduled_for' => $publication->scheduled_for?->toIso8601String(),
                'published_at' => $publication->published_at?->toIso8601String(),
                'instagram_media_id' => $publication->instagram_media_id,
            ],
            'calendar' => [
                'item_id' => $calendarItem?->id,
                'plan_id' => $calendarItem?->calendar_plan_id,
                'planned_for' => $calendarItem?->planned_for?->toIso8601String(),
                'slot_source' => $calendarItem?->slot_source,
                'slot_confidence' => $calendarItem?->slot_confidence,
            ],
            'draft' => $draft ? [
                'id' => $draft->id,
                'version' => $draft->version,
                'director_run_id' => $draft->smm_director_run_id,
                'generation_run_id' => $draft->generation_run_id,
                'autopilot_run_id' => is_array($draft->generationRun?->request)
                    ? ($draft->generationRun->request['autopilot_run_id'] ?? null)
                    : null,
                'language' => $draft->language,
                'content_type' => $draft->content_type,
                'funnel_stage' => $draft->funnel_stage,
                'target_audience' => $draft->target_audience,
                'content_pillar' => $draft->content_pillar,
                'angle' => $draft->angle,
                'hook' => $draft->hook,
                'headline' => $draft->headline,
                'cta' => $draft->cta,
            ] : null,
            'visual' => $visual ? [
                'id' => $visual->id,
                'version' => $visual->version,
                'asset_type' => $visual->asset_type,
                'purpose' => $visual->purpose,
                'model' => $visual->model,
                'carousel_set_uuid' => $visualMetadata['carousel_set_uuid'] ?? null,
                'carousel_asset_ids' => $visualMetadata['carousel_asset_ids'] ?? [],
                'source_media_asset_id' => $visualMetadata['source_media_asset_id'] ?? null,
                'reel_blueprint' => $visualMetadata['reel_blueprint'] ?? null,
            ] : null,
            'campaign' => $campaignItem ? [
                'campaign_item_id' => $campaignItem->id,
                'campaign_plan_id' => $campaignItem->social_campaign_plan_id,
                'campaign_uuid' => $campaignItem->campaign?->uuid,
                'campaign_name' => $campaignItem->campaign?->name,
                'objective' => $campaignItem->campaign?->objective,
                'revenue_opportunity_id' => $campaignItem->revenue_opportunity_id,
                'commercial_goal' => $campaignItem->commercial_goal,
                'primary_kpi' => $campaignItem->primary_kpi,
                'offer_angle' => $campaignItem->offer_angle,
                'content_role' => $campaignItem->content_role,
                'sequence' => $campaignItem->sequence,
            ] : null,
            'experiment' => $experiment ? [
                'assignment_id' => $experiment->id,
                'experiment_id' => $experiment->social_experiment_id,
                'experiment_uuid' => $experiment->experiment?->uuid,
                'dimension' => $experiment->experiment?->dimension,
                'hypothesis' => $experiment->experiment?->hypothesis,
                'variant_id' => $experiment->social_experiment_variant_id,
                'variant_key' => $experiment->variant?->key,
                'variant_label' => $experiment->variant?->label,
            ] : null,
        ];
    }

    private function integer(mixed $value): ?int
    {
        return is_numeric($value) ? max(0, (int) $value) : null;
    }

    private function rate(?int $numerator, ?int $denominator): ?float
    {
        if ($numerator === null || $denominator === null || $denominator <= 0) {
            return null;
        }

        return round(($numerator / $denominator) * 100, 6);
    }
}
