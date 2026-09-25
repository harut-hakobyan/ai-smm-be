<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialMediaItem;
use App\Models\SocialPublication;
use App\Models\SocialVideoProfile;
use App\Models\Tenant;
use Illuminate\Support\Collection;

final class BuildTenantReelIntelligence
{
    private const MIN_READY_POSTS = 6;
    private const MIN_READY_REACH = 2500;

    /** @return array<string,mixed> */
    public function build(Tenant $tenant, int $days = 120): array
    {
        $days = max(30, min(365, $days));

        $media = SocialMediaItem::query()
            ->where('tenant_id', $tenant->id)
            ->where('platform', 'instagram')
            ->where('published_at', '>=', now()->subDays($days))
            ->where(function ($query): void {
                $query
                    ->whereRaw('UPPER(media_type) = ?', ['VIDEO'])
                    ->orWhereRaw('UPPER(media_product_type) = ?', ['REELS']);
            })
            ->with(['latestInsight', 'videoProfile'])
            ->latest('published_at')
            ->limit(160)
            ->get();

        $publications = SocialPublication::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn(
                'instagram_media_id',
                $media->pluck('external_id')->filter()->values()->all(),
            )
            ->with('lockedVisualAsset')
            ->get()
            ->keyBy('instagram_media_id');

        $observations = collect();
        $measuredPosts = 0;
        $totalReach = 0;

        foreach ($media as $item) {
            $profile = $item->videoProfile;
            $insight = $item->latestInsight;

            if (! $profile instanceof SocialVideoProfile || ! $insight) {
                continue;
            }

            $reach = (int) ($insight->reach ?? 0);
            if ($reach <= 0) {
                continue;
            }

            $measuredPosts++;
            $totalReach += $reach;

            $durationSeconds = $profile->duration_ms !== null
                ? $profile->duration_ms / 1000
                : 0;

            $traits = [
                'orientation' => (string) $profile->orientation,
                'source_duration' => $this->durationBucket($durationSeconds),
                'opening_scene_type' => (string) $profile->opening_scene_type,
                'dominant_scene_type' => (string) $profile->dominant_scene_type,
                'human_presence' => (string) $profile->human_presence,
                'lighting' => (string) $profile->lighting,
                'visual_energy' => (string) $profile->visual_energy,
                'scene_variety' => (string) $profile->scene_variety,
                'authenticity' => (string) $profile->authenticity,
            ];

            $publication = $publications->get((string) $item->external_id);
            $metadata = is_array($publication?->lockedVisualAsset?->metadata)
                ? $publication->lockedVisualAsset->metadata
                : [];
            $blueprint = is_array($metadata['reel_blueprint'] ?? null)
                ? $metadata['reel_blueprint']
                : [];

            if ($blueprint !== []) {
                $segments = is_array($blueprint['segments'] ?? null)
                    ? $blueprint['segments']
                    : [];

                $overlayCount = count(array_filter([
                    $blueprint['opening_text'] ?? null,
                    $blueprint['closing_text'] ?? null,
                ], static fn ($value): bool =>
                    is_string($value) && trim($value) !== ''
                ));

                $traits += [
                    'reel_duration' => $this->durationBucket(
                        (float) ($blueprint['target_duration_seconds'] ?? 0),
                    ),
                    'segment_count' => $this->segmentBucket(count($segments)),
                    'pacing' => (string) ($blueprint['pacing'] ?? ''),
                    'hook_style' => (string) ($blueprint['hook_style'] ?? ''),
                    'overlay_density' => $overlayCount === 0
                        ? 'none'
                        : ($overlayCount === 1 ? 'light' : 'opening_and_close'),
                ];
            }

            foreach ($traits as $dimension => $value) {
                if (! is_string($value) || $value === '' || $value === 'unknown') {
                    continue;
                }

                $observations->push([
                    'media_id' => $item->id,
                    'dimension' => $dimension,
                    'value' => $value,
                    'reach' => $reach,
                    'interactions' => (int) ($insight->total_interactions ?? 0),
                    'saved' => (int) ($insight->saved ?? 0),
                    'shares' => (int) ($insight->shares ?? 0),
                    'comments' => (int) ($insight->comments ?? 0),
                    'avg_watch_time_ms' => (int) ($insight->avg_watch_time_ms ?? 0),
                    'duration_ms' => (int) ($profile->duration_ms ?? 0),
                    'observed_at' => $item->published_at,
                ]);
            }
        }

        $patterns = $observations
            ->groupBy(static fn (array $row): string =>
                $row['dimension'].'|'.$row['value']
            )
            ->map(fn (Collection $group): array => $this->pattern($group))
            ->sortByDesc(static fn (array $row): array => [
                $row['confidence'] === 'high'
                    ? 2
                    : ($row['confidence'] === 'medium' ? 1 : 0),
                $row['signal_score'],
                $row['sample_size'],
            ])
            ->values();

        return [
            'ready' => $measuredPosts >= self::MIN_READY_POSTS
                && $totalReach >= self::MIN_READY_REACH,
            'window_days' => $days,
            'measured_posts' => $measuredPosts,
            'total_reach' => $totalReach,
            'reliable_patterns' => $patterns
                ->whereIn('confidence', ['medium', 'high'])
                ->take(18)
                ->values()
                ->all(),
            'provisional_patterns' => $patterns
                ->where('confidence', 'low')
                ->take(14)
                ->values()
                ->all(),
            'recent_profiles' => $media
                ->filter(fn (SocialMediaItem $item): bool =>
                    $item->videoProfile instanceof SocialVideoProfile
                )
                ->take(12)
                ->map(fn (SocialMediaItem $item): array =>
                    $this->profileRow($item)
                )
                ->values()
                ->all(),
            'rules' => [
                'high_confidence_requires' => 'At least 6 measured Reels and 2500 reach for that trait.',
                'medium_confidence_requires' => 'At least 3 measured Reels and 1000 reach for that trait.',
                'low_confidence_use' => 'Exploration only; do not optimize toward it.',
                'selection_rule' => 'Only medium/high-confidence Reel patterns may materially steer Reel structure or source-video choices.',
                'objective' => 'Instagram Reel reach, watch quality, saves, shares and meaningful interactions.',
                'no_sensitive_inference' => true,
            ],
        ];
    }

    /** @param Collection<int,array<string,mixed>> $group */
    private function pattern(Collection $group): array
    {
        $first = $group->first();
        $sample = $group->pluck('media_id')->unique()->count();
        $reach = (int) $group->sum('reach');
        $interactions = (int) $group->sum('interactions');
        $saved = (int) $group->sum('saved');
        $shares = (int) $group->sum('shares');
        $comments = (int) $group->sum('comments');
        $averageReach = $sample > 0 ? (int) round($reach / $sample) : 0;

        $engagementRate = $reach > 0
            ? ($interactions / $reach) * 100
            : 0.0;
        $saveRate = $reach > 0 ? ($saved / $reach) * 100 : 0.0;
        $shareRate = $reach > 0 ? ($shares / $reach) * 100 : 0.0;
        $commentRate = $reach > 0 ? ($comments / $reach) * 100 : 0.0;

        $watchRatios = $group
            ->filter(static fn (array $row): bool =>
                (int) $row['avg_watch_time_ms'] > 0
                && (int) $row['duration_ms'] > 0
            )
            ->map(static fn (array $row): float =>
                min(1.5, $row['avg_watch_time_ms'] / $row['duration_ms'])
            );

        $averageWatchRatio = $watchRatios->isNotEmpty()
            ? (float) $watchRatios->avg()
            : null;

        $watchBonus = $averageWatchRatio !== null
            ? min(25.0, $averageWatchRatio * 20)
            : 0.0;

        $signal = $averageReach * (
            1 + (
                $engagementRate
                + 2 * $saveRate
                + 2 * $shareRate
                + $commentRate
                + $watchBonus
            ) / 100
        );

        return [
            'dimension' => $first['dimension'],
            'value' => $first['value'],
            'sample_size' => $sample,
            'total_reach' => $reach,
            'average_reach' => $averageReach,
            'engagement_rate' => round($engagementRate, 3),
            'save_rate' => round($saveRate, 3),
            'share_rate' => round($shareRate, 3),
            'comment_rate' => round($commentRate, 3),
            'average_watch_ratio' => $averageWatchRatio !== null
                ? round($averageWatchRatio, 3)
                : null,
            'signal_score' => round($signal, 3),
            'confidence' => $sample >= 6 && $reach >= 2500
                ? 'high'
                : ($sample >= 3 && $reach >= 1000 ? 'medium' : 'low'),
            'last_observed_at' => $group->max('observed_at')?->toIso8601String(),
        ];
    }

    private function durationBucket(float $seconds): string
    {
        if ($seconds <= 0) return 'unknown';
        if ($seconds <= 10) return 'up_to_10s';
        if ($seconds <= 20) return '11_to_20s';
        if ($seconds <= 35) return '21_to_35s';

        return 'over_35s';
    }

    private function segmentBucket(int $segments): string
    {
        return match (true) {
            $segments <= 1 => 'one_segment',
            $segments === 2 => 'two_segments',
            $segments <= 4 => 'three_to_four',
            default => 'five_plus',
        };
    }

    /** @return array<string,mixed> */
    private function profileRow(SocialMediaItem $item): array
    {
        $profile = $item->videoProfile;

        return [
            'media_id' => $item->id,
            'published_at' => $item->published_at?->toIso8601String(),
            'duration_seconds' => $profile?->duration_ms !== null
                ? round($profile->duration_ms / 1000, 1)
                : null,
            'orientation' => $profile?->orientation,
            'has_audio' => $profile?->has_audio,
            'opening_scene_type' => $profile?->opening_scene_type,
            'dominant_scene_type' => $profile?->dominant_scene_type,
            'human_presence' => $profile?->human_presence,
            'lighting' => $profile?->lighting,
            'visual_energy' => $profile?->visual_energy,
            'scene_variety' => $profile?->scene_variety,
            'authenticity' => $profile?->authenticity,
            'summary' => $profile?->summary,
            'tags' => $profile?->tags ?? [],
            'confidence' => $profile?->confidence,
        ];
    }
}
