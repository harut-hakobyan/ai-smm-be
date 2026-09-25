<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialLearningPattern;
use App\Models\SocialMediaItem;
use App\Models\Tenant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class RefreshSocialLearningPatterns
{
    /** @return array{patterns:int,media:int,total_reach:int,window_days:int} */
    public function refresh(Tenant $tenant, int $days = 120): array
    {
        $windowDays = max(30, min(365, $days));

        $media = SocialMediaItem::query()
            ->with('latestInsight')
            ->where('tenant_id', $tenant->id)
            ->where('platform', 'instagram')
            ->where('published_at', '>=', now()->subDays($windowDays))
            ->latest('published_at')
            ->limit(250)
            ->get()
            ->filter(static fn (SocialMediaItem $item): bool =>
                (int) ($item->latestInsight?->reach ?? 0) > 0
            )
            ->values();

        $rows = collect();
        $rows->push(...$this->aggregate(
            $media,
            'format',
            fn (SocialMediaItem $item): string => $this->format($item),
        ));
        $rows->push(...$this->aggregate(
            $media,
            'posting_window',
            fn (SocialMediaItem $item): string => $item->published_at
                ? $item->published_at->setTimezone($tenant->timezone)->format('N-H')
                : 'unknown',
        ));

        DB::transaction(function () use ($tenant, $rows): void {
            $seen = [];

            foreach ($rows as $row) {
                $key = $row['dimension'].'|'.$row['value'].'|'.$row['scope_locale'];
                $seen[] = $key;

                SocialLearningPattern::query()->updateOrCreate(
                    [
                        'tenant_id' => $tenant->id,
                        'platform' => 'instagram',
                        'dimension' => $row['dimension'],
                        'value' => $row['value'],
                        'scope_locale' => $row['scope_locale'],
                    ],
                    $row,
                );
            }

            SocialLearningPattern::query()
                ->where('tenant_id', $tenant->id)
                ->where('platform', 'instagram')
                ->get()
                ->each(function (SocialLearningPattern $pattern) use ($seen): void {
                    $key = $pattern->dimension.'|'.$pattern->value.'|'.$pattern->scope_locale;

                    if (! in_array($key, $seen, true)) {
                        $pattern->delete();
                    }
                });
        });

        return [
            'patterns' => $rows->count(),
            'media' => $media->count(),
            'total_reach' => (int) $media->sum(
                fn (SocialMediaItem $item): int => (int) ($item->latestInsight?->reach ?? 0),
            ),
            'window_days' => $windowDays,
        ];
    }

    /**
     * @param Collection<int,SocialMediaItem> $media
     * @param callable(SocialMediaItem):string $key
     * @return list<array<string,mixed>>
     */
    private function aggregate(Collection $media, string $dimension, callable $key): array
    {
        return $media
            ->groupBy($key)
            ->filter(static fn (Collection $group, int|string $value): bool =>
                (string) $value !== '' && (string) $value !== 'unknown'
            )
            ->map(function (Collection $group, int|string $rawValue) use ($dimension): array {
                $sample = $group->count();
                $reach = (int) $group->sum(
                    fn (SocialMediaItem $item): int => (int) ($item->latestInsight?->reach ?? 0),
                );
                $interactions = (int) $group->sum(
                    fn (SocialMediaItem $item): int => (int) ($item->latestInsight?->total_interactions ?? 0),
                );
                $saved = (int) $group->sum(
                    fn (SocialMediaItem $item): int => (int) ($item->latestInsight?->saved ?? 0),
                );
                $shares = (int) $group->sum(
                    fn (SocialMediaItem $item): int => (int) ($item->latestInsight?->shares ?? 0),
                );

                $averageReach = $sample > 0 ? (int) round($reach / $sample) : 0;
                $engagementRate = $reach > 0 ? ($interactions / $reach) * 100 : null;
                $saveRate = $reach > 0 ? ($saved / $reach) * 100 : null;
                $shareRate = $reach > 0 ? ($shares / $reach) * 100 : null;
                $signalScore = $averageReach * (
                    1 + (($engagementRate ?? 0) + 2 * ($saveRate ?? 0) + 2 * ($shareRate ?? 0)) / 100
                );

                $published = $group
                    ->filter(static fn (SocialMediaItem $item): bool => $item->published_at !== null)
                    ->pluck('published_at');

                return [
                    'dimension' => $dimension,
                    'value' => mb_substr((string) $rawValue, 0, 191),
                    'scope_locale' => '*',
                    'sample_size' => $sample,
                    'total_reach' => $reach,
                    'total_interactions' => $interactions,
                    'total_saved' => $saved,
                    'total_shares' => $shares,
                    'average_reach' => $averageReach,
                    'average_engagement_rate' => $engagementRate !== null
                        ? round($engagementRate, 4)
                        : null,
                    'average_save_rate' => $saveRate !== null ? round($saveRate, 4) : null,
                    'average_share_rate' => $shareRate !== null ? round($shareRate, 4) : null,
                    'signal_score' => round($signalScore, 4),
                    'confidence' => $this->confidence($sample, $reach),
                    'evidence' => [
                        'sample_size' => $sample,
                        'total_reach' => $reach,
                        'total_interactions' => $interactions,
                        'saved' => $saved,
                        'shares' => $shares,
                    ],
                    'first_observed_at' => $published->min(),
                    'last_observed_at' => $published->max(),
                    'refreshed_at' => now(),
                ];
            })
            ->values()
            ->all();
    }

    private function confidence(int $sample, int $reach): string
    {
        if ($sample >= 12 && $reach >= 5000) {
            return 'high';
        }

        if ($sample >= 5 && $reach >= 1500) {
            return 'medium';
        }

        return 'low';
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
