<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialMediaItem;
use App\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

final class BuildTenantSeasonalityIntelligence
{
    /** @return array<string,mixed> */
    public function build(Tenant $tenant, int $days = 365, int $horizonMonths = 3): array
    {
        $days = max(90, min(730, $days));
        $horizonMonths = max(1, min(6, $horizonMonths));

        $media = SocialMediaItem::query()
            ->with('latestInsight')
            ->where('tenant_id', $tenant->id)
            ->where('platform', 'instagram')
            ->where('published_at', '>=', now()->subDays($days))
            ->latest('published_at')
            ->limit(300)
            ->get();

        $observations = collect();

        foreach ($media as $item) {
            if (! $item->published_at || ! $item->latestInsight) {
                continue;
            }

            $reach = (int) ($item->latestInsight->reach ?? 0);
            if ($reach <= 0) {
                continue;
            }

            $published = $item->published_at->setTimezone($tenant->timezone);
            $base = [
                'media_id' => $item->id,
                'reach' => $reach,
                'interactions' => (int) ($item->latestInsight->total_interactions ?? 0),
                'saved' => (int) ($item->latestInsight->saved ?? 0),
                'shares' => (int) ($item->latestInsight->shares ?? 0),
                'comments' => (int) ($item->latestInsight->comments ?? 0),
                'observed_at' => $published,
            ];

            $observations->push([
                ...$base,
                'dimension' => 'calendar_month',
                'value' => $published->format('m'),
            ]);

            $observations->push([
                ...$base,
                'dimension' => 'calendar_quarter',
                'value' => 'Q'.(string) $published->quarter,
            ]);
        }

        $patterns = $observations
            ->groupBy(static fn (array $row): string => $row['dimension'].'|'.$row['value'])
            ->map(fn (Collection $group): array => $this->pattern($group))
            ->sortByDesc(static fn (array $row): array => [
                $row['confidence'] === 'high' ? 2 : ($row['confidence'] === 'medium' ? 1 : 0),
                $row['signal_score'],
            ])
            ->values();

        $now = CarbonImmutable::now($tenant->timezone)->startOfMonth();

        return [
            'window_days' => $days,
            'measured_media' => $observations->pluck('media_id')->unique()->count(),
            'calendar' => [
                'timezone' => $tenant->timezone,
                'current_month' => (int) $now->month,
                'current_month_name' => $now->format('F'),
                'current_quarter' => 'Q'.(string) $now->quarter,
                'upcoming' => collect(range(0, $horizonMonths - 1))
                    ->map(static function (int $offset) use ($now): array {
                        $month = $now->addMonths($offset);

                        return [
                            'month' => (int) $month->month,
                            'month_name' => $month->format('F'),
                            'year' => (int) $month->year,
                            'quarter' => 'Q'.(string) $month->quarter,
                        ];
                    })
                    ->all(),
            ],
            'reliable_patterns' => $patterns
                ->whereIn('confidence', ['medium', 'high'])
                ->take(18)
                ->values()
                ->all(),
            'provisional_patterns' => $patterns
                ->where('confidence', 'low')
                ->take(12)
                ->values()
                ->all(),
            'rules' => [
                'historical_performance_only' => true,
                'no_weather_or_operational_claims' => true,
                'month_or_quarter_is_not_proof_of_current_demand' => true,
                'low_confidence_is_exploratory' => true,
                'copy_rule' => 'Calendar context may guide timing and creative framing, but it must not create unsupported seasonal facts, events, availability or weather claims.',
            ],
        ];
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
            'dimension' => $first['dimension'],
            'value' => $first['value'],
            'sample_size' => $sample,
            'total_reach' => $reach,
            'average_reach' => $averageReach,
            'engagement_rate' => round($engagementRate, 3),
            'save_rate' => round($saveRate, 3),
            'share_rate' => round($shareRate, 3),
            'comment_rate' => round($commentRate, 3),
            'signal_score' => round($signalScore, 3),
            'confidence' => $sample >= 8 && $reach >= 3000
                ? 'high'
                : ($sample >= 4 && $reach >= 1000 ? 'medium' : 'low'),
            'last_observed_at' => $group->max('observed_at')?->toIso8601String(),
        ];
    }
}
