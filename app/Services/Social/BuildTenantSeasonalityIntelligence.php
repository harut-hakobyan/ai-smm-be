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
    public function forPlanner(Tenant $tenant): array
    {
        $settings = $tenant->settings()->first();
        $enabled = $settings?->seasonality_intelligence_enabled ?? true;
        $days = max(90, min(730, (int) ($settings?->seasonality_learning_window_days ?? 365)));
        $horizonMonths = max(1, min(6, (int) ($settings?->seasonality_horizon_months ?? 3)));

        if (! $enabled) {
            return [
                'enabled' => false,
                'calendar' => $this->calendar($tenant, $horizonMonths),
                'reliable_patterns' => [],
                'provisional_patterns' => [],
                'rules' => $this->rules(),
            ];
        }

        $patterns = $this->patterns($tenant, $days);

        return [
            'enabled' => true,
            'window_days' => $days,
            'calendar' => $this->calendar($tenant, $horizonMonths),
            'reliable_patterns' => collect($patterns)
                ->whereIn('confidence', ['medium', 'high'])
                ->take(18)
                ->values()
                ->all(),
            'provisional_patterns' => collect($patterns)
                ->where('confidence', 'low')
                ->take(12)
                ->values()
                ->all(),
            'rules' => $this->rules(),
        ];
    }

    /** @return list<array<string,mixed>> */
    private function patterns(Tenant $tenant, int $days): array
    {
        $media = SocialMediaItem::query()
            ->with('latestInsight')
            ->where('tenant_id', $tenant->id)
            ->where('platform', 'instagram')
            ->where('published_at', '>=', now()->subDays($days))
            ->latest('published_at')
            ->limit(300)
            ->get()
            ->filter(static fn (SocialMediaItem $item): bool =>
                (int) ($item->latestInsight?->reach ?? 0) > 0
            )
            ->values();

        $observations = collect();

        foreach ($media as $item) {
            if (! $item->published_at) {
                continue;
            }

            $published = CarbonImmutable::parse($item->published_at)
                ->setTimezone($tenant->timezone);
            $reach = (int) ($item->latestInsight?->reach ?? 0);
            $interactions = (int) ($item->latestInsight?->total_interactions ?? 0);
            $saved = (int) ($item->latestInsight?->saved ?? 0);
            $shares = (int) ($item->latestInsight?->shares ?? 0);

            foreach ([
                ['dimension' => 'calendar_month', 'value' => $published->format('m')],
                ['dimension' => 'season', 'value' => $this->season((int) $published->month)],
            ] as $row) {
                $observations->push([
                    ...$row,
                    'media_item_id' => $item->id,
                    'reach' => $reach,
                    'interactions' => $interactions,
                    'saved' => $saved,
                    'shares' => $shares,
                    'observed_at' => $published,
                ]);
            }
        }

        return $observations
            ->groupBy(static fn (array $row): string => $row['dimension'].'|'.$row['value'])
            ->map(fn (Collection $group): array => $this->pattern($group))
            ->sortByDesc(static fn (array $row): array => [
                $row['confidence'] === 'high' ? 2 : ($row['confidence'] === 'medium' ? 1 : 0),
                $row['signal_score'],
                $row['sample_size'],
            ])
            ->values()
            ->all();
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
        $averageReach = $sample > 0 ? (int) round($reach / $sample) : 0;
        $engagement = $reach > 0 ? round(($interactions / $reach) * 100, 3) : null;
        $saveRate = $reach > 0 ? round(($saved / $reach) * 100, 3) : null;
        $shareRate = $reach > 0 ? round(($shares / $reach) * 100, 3) : null;
        $signalScore = round($averageReach * (
            1 + (
                (float) ($engagement ?? 0)
                + 2 * (float) ($saveRate ?? 0)
                + 2 * (float) ($shareRate ?? 0)
            ) / 100
        ), 2);

        $confidence = $sample >= 8 && $reach >= 3000
            ? 'high'
            : ($sample >= 4 && $reach >= 1000 ? 'medium' : 'low');

        return [
            'dimension' => $first['dimension'],
            'value' => $first['value'],
            'sample_size' => $sample,
            'total_reach' => $reach,
            'average_reach' => $averageReach,
            'average_engagement_rate' => $engagement,
            'average_save_rate' => $saveRate,
            'average_share_rate' => $shareRate,
            'signal_score' => $signalScore,
            'confidence' => $confidence,
            'last_observed_at' => $group->max('observed_at')?->toIso8601String(),
        ];
    }

    /** @return array<string,mixed> */
    private function calendar(Tenant $tenant, int $horizonMonths): array
    {
        $now = CarbonImmutable::now($tenant->timezone)->startOfMonth();

        return [
            'current_month' => (int) $now->month,
            'current_month_name' => $now->format('F'),
            'current_season' => $this->season((int) $now->month),
            'upcoming' => collect(range(0, $horizonMonths - 1))
                ->map(function (int $offset) use ($now): array {
                    $month = $now->addMonths($offset);

                    return [
                        'month' => (int) $month->month,
                        'month_name' => $month->format('F'),
                        'year' => (int) $month->year,
                        'season' => $this->season((int) $month->month),
                    ];
                })
                ->all(),
        ];
    }

    private function season(int $month): string
    {
        return match ($month) {
            12, 1, 2 => 'winter',
            3, 4, 5 => 'spring',
            6, 7, 8 => 'summer',
            default => 'autumn',
        };
    }

    /** @return array<string,mixed> */
    private function rules(): array
    {
        return [
            'performance_rule' => 'Only medium/high-confidence month or season patterns may materially steer strategy.',
            'low_confidence_use' => 'Exploration only.',
            'public_copy_rule' => 'Calendar season is planning context, not proof of weather, availability, events, inventory or operating conditions.',
            'factual_rule' => 'Any public seasonal claim must still be supported by verified tenant business knowledge.',
        ];
    }
}
