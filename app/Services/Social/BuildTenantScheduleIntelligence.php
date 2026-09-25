<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialMediaItem;
use App\Models\Tenant;
use Illuminate\Support\Collection;

final class BuildTenantScheduleIntelligence
{
    /** @return array<string,mixed> */
    public function build(Tenant $tenant, int $days = 120): array
    {
        $days = max(30, min(365, $days));

        $media = SocialMediaItem::query()
            ->with('latestInsight')
            ->where('tenant_id', $tenant->id)
            ->where('platform', 'instagram')
            ->where('published_at', '>=', now()->subDays($days))
            ->latest('published_at')
            ->limit(300)
            ->get()
            ->filter(static fn (SocialMediaItem $item): bool =>
                $item->published_at !== null
                && (int) ($item->latestInsight?->reach ?? 0) > 0
            )
            ->values();

        $observations = collect();

        foreach ($media as $item) {
            $published = $item->published_at?->setTimezone($tenant->timezone);
            if ($published === null) {
                continue;
            }

            $format = $this->format($item);
            $window = $published->format('N-H');

            $base = [
                'media_id' => $item->id,
                'reach' => (int) ($item->latestInsight?->reach ?? 0),
                'interactions' => (int) ($item->latestInsight?->total_interactions ?? 0),
                'saved' => (int) ($item->latestInsight?->saved ?? 0),
                'shares' => (int) ($item->latestInsight?->shares ?? 0),
                'comments' => (int) ($item->latestInsight?->comments ?? 0),
            ];

            $observations->push([
                ...$base,
                'dimension' => 'posting_window',
                'value' => $window,
                'format' => '*',
            ]);

            $observations->push([
                ...$base,
                'dimension' => 'format_posting_window',
                'value' => $window,
                'format' => $format,
            ]);
        }

        $patterns = $observations
            ->groupBy(static fn (array $row): string =>
                $row['dimension'].'|'.$row['format'].'|'.$row['value']
            )
            ->map(fn (Collection $group): array => $this->pattern($group))
            ->sortByDesc(static fn (array $row): array => [
                $row['confidence'] === 'high' ? 2 : ($row['confidence'] === 'medium' ? 1 : 0),
                $row['signal_score'],
                $row['sample_size'],
            ])
            ->values();

        $measuredMedia = $media->count();
        $totalReach = (int) $media->sum(
            fn (SocialMediaItem $item): int => (int) ($item->latestInsight?->reach ?? 0),
        );

        return [
            'window_days' => $days,
            'timezone' => $tenant->timezone,
            'measured_media' => $measuredMedia,
            'total_reach' => $totalReach,
            'ready' => $measuredMedia >= 5 && $totalReach >= 1000,
            'reliable_patterns' => $patterns
                ->whereIn('confidence', ['medium', 'high'])
                ->take(30)
                ->values()
                ->all(),
            'provisional_patterns' => $patterns
                ->where('confidence', 'low')
                ->take(24)
                ->values()
                ->all(),
            'rules' => [
                'frequency_bounds' => ['minimum' => 3, 'maximum' => 7],
                'preferred_local_hours' => ['minimum' => 8, 'maximum' => 22],
                'avoid_same_day_clustering' => true,
                'format_specific_patterns_preferred' => true,
                'low_confidence_is_exploratory' => true,
                'baseline_when_insufficient_data' => true,
            ],
        ];
    }

    /** @return list<array<string,mixed>> */
    public function rankedWindows(
        Tenant $tenant,
        ?string $format = null,
        int $days = 120,
    ): array {
        $context = $this->build($tenant, $days);
        $format = in_array($format, ['photo', 'carousel', 'reel'], true)
            ? $format
            : null;

        $all = collect([
            ...$context['reliable_patterns'],
            ...$context['provisional_patterns'],
        ]);

        $formatRows = $format === null
            ? collect()
            : $all
                ->where('dimension', 'format_posting_window')
                ->where('format', $format);

        $generalRows = $all
            ->where('dimension', 'posting_window')
            ->where('format', '*');

        return $formatRows
            ->concat($generalRows)
            ->unique(static fn (array $row): string => (string) $row['value'])
            ->take(24)
            ->values()
            ->all();
    }

    /** @param Collection<int,array<string,mixed>> $group
     *  @return array<string,mixed>
     */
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
        $engagement = $reach > 0 ? ($interactions / $reach) * 100 : 0.0;
        $saveRate = $reach > 0 ? ($saved / $reach) * 100 : 0.0;
        $shareRate = $reach > 0 ? ($shares / $reach) * 100 : 0.0;
        $commentRate = $reach > 0 ? ($comments / $reach) * 100 : 0.0;

        $score = $averageReach * (
            1 + (
                $engagement
                + 2 * $saveRate
                + 2 * $shareRate
                + $commentRate
            ) / 100
        );

        return [
            'dimension' => $first['dimension'],
            'format' => $first['format'],
            'value' => $first['value'],
            'sample_size' => $sample,
            'total_reach' => $reach,
            'average_reach' => $averageReach,
            'engagement_rate' => round($engagement, 3),
            'save_rate' => round($saveRate, 3),
            'share_rate' => round($shareRate, 3),
            'comment_rate' => round($commentRate, 3),
            'signal_score' => round($score, 3),
            'confidence' => $sample >= 10 && $reach >= 5000
                ? 'high'
                : ($sample >= 4 && $reach >= 1000 ? 'medium' : 'low'),
        ];
    }

    private function format(SocialMediaItem $item): string
    {
        if (strtoupper((string) $item->media_product_type) === 'REELS') {
            return 'reel';
        }

        if (strtoupper((string) $item->media_type) === 'CAROUSEL_ALBUM') {
            return 'carousel';
        }

        return 'photo';
    }
}
