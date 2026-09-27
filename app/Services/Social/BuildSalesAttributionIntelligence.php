<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialSalesOrder;
use App\Models\Tenant;
use Illuminate\Support\Collection;

final class BuildSalesAttributionIntelligence
{
    /** @return array<string,mixed> */
    public function build(Tenant $tenant, int $days = 90): array
    {
        $orders = SocialSalesOrder::query()
            ->where('tenant_id', $tenant->id)
            ->where('ordered_at', '>=', now()->subDays(max(1, $days)))
            ->where('status', '!=', 'cancelled')
            ->with(['attributions.campaignItem', 'attributions.publication'])
            ->latest('ordered_at')
            ->limit(2000)
            ->get();

        $recognizedOrders = $orders
            ->whereIn('status', ['confirmed', 'completed'])
            ->values();

        $attributions = $recognizedOrders
            ->flatMap(function (SocialSalesOrder $order) {
                return $order->attributions->each(
                    static fn ($attribution) => $attribution->setRelation('order', $order),
                );
            })
            ->values();

        $reliable = $attributions
            ->whereIn('confidence', ['high', 'medium'])
            ->values();

        return [
            'window_days' => $days,
            'orders' => $orders->count(),
            'completed_orders' => $orders->where('status', 'completed')->count(),
            'confirmed_orders' => $orders->where('status', 'confirmed')->count(),
            'pending_orders' => $orders->where('status', 'pending')->count(),
            'attributed_orders' => $recognizedOrders
                ->filter(fn (SocialSalesOrder $order): bool => $order->attributions->isNotEmpty())
                ->count(),
            'revenue_by_currency' => $this->revenueByCurrency($recognizedOrders),
            'attributed_revenue_by_currency' => $this->attributedRevenueByCurrency($attributions),
            'reliable_attributed_revenue_by_currency' => $this->attributedRevenueByCurrency($reliable),
            'confidence_mix' => [
                'high' => $attributions->where('confidence', 'high')->count(),
                'medium' => $attributions->where('confidence', 'medium')->count(),
                'low' => $attributions->where('confidence', 'low')->count(),
            ],
            'top_revenue_opportunities' => $this->topOpportunities($recognizedOrders),
            'top_commercial_goals' => $this->topCommercialGoals($recognizedOrders),
            'top_publications' => $this->topPublications($recognizedOrders),
            'measurement_readiness' => [
                'has_orders' => $orders->isNotEmpty(),
                'has_attributed_orders' => $attributions->isNotEmpty(),
                'has_reliable_attribution' => $reliable->isNotEmpty(),
                'coverage_percent' => $recognizedOrders->count() > 0
                    ? round(($recognizedOrders->filter(
                        fn (SocialSalesOrder $order): bool => $order->attributions->isNotEmpty()
                    )->count() / $recognizedOrders->count()) * 100, 2)
                    : 0,
            ],
            'privacy' => [
                'customer_pii_in_ai_context' => false,
                'raw_dm_text_in_ai_context' => false,
                'aggregates_only' => true,
            ],
        ];
    }

    /** @param Collection<int,SocialSalesOrder> $orders @return array<string,float> */
    private function revenueByCurrency(Collection $orders): array
    {
        return $orders
            ->groupBy('currency')
            ->map(fn (Collection $group): float =>
                round((float) $group->sum('total_amount'), 2)
            )
            ->sortKeys()
            ->all();
    }

    /** @param Collection<int,mixed> $attributions @return array<string,float> */
    private function attributedRevenueByCurrency(Collection $attributions): array
    {
        return $attributions
            ->groupBy(fn ($row): string => (string) ($row->order?->currency ?? 'UNKNOWN'))
            ->map(fn (Collection $group): float =>
                round((float) $group->sum('attributed_revenue'), 2)
            )
            ->sortKeys()
            ->all();
    }

    /** @param Collection<int,SocialSalesOrder> $orders @return list<array<string,mixed>> */
    private function topOpportunities(Collection $orders): array
    {
        return $orders
            ->flatMap(function (SocialSalesOrder $order): array {
                return $order->attributions
                    ->filter(fn ($a): bool => filled($a->revenue_opportunity_id))
                    ->map(fn ($a): array => [
                        'opportunity_id' => $a->revenue_opportunity_id,
                        'currency' => $order->currency,
                        'revenue' => (float) $a->attributed_revenue,
                        'order_id' => $order->id,
                        'confidence' => $a->confidence,
                    ])->all();
            })
            ->groupBy(fn (array $row): string =>
                $row['currency'].'|'.$row['opportunity_id']
            )
            ->map(function (Collection $group): array {
                $first = $group->first();

                return [
                    'opportunity_id' => $first['opportunity_id'],
                    'currency' => $first['currency'],
                    'orders' => $group->pluck('order_id')->unique()->count(),
                    'attributed_revenue' => round((float) $group->sum('revenue'), 2),
                    'high_confidence_orders' => $group
                        ->where('confidence', 'high')
                        ->pluck('order_id')
                        ->unique()
                        ->count(),
                ];
            })
            ->sortByDesc(fn (array $row): array => [
                $row['attributed_revenue'],
                $row['orders'],
            ])
            ->take(12)
            ->values()
            ->all();
    }

    /** @param Collection<int,SocialSalesOrder> $orders @return list<array<string,mixed>> */
    private function topCommercialGoals(Collection $orders): array
    {
        return $orders
            ->flatMap(function (SocialSalesOrder $order): array {
                return $order->attributions
                    ->filter(fn ($a): bool => filled($a->campaignItem?->commercial_goal))
                    ->map(fn ($a): array => [
                        'commercial_goal' => $a->campaignItem->commercial_goal,
                        'currency' => $order->currency,
                        'revenue' => (float) $a->attributed_revenue,
                        'order_id' => $order->id,
                    ])->all();
            })
            ->groupBy(fn (array $row): string =>
                $row['currency'].'|'.$row['commercial_goal']
            )
            ->map(function (Collection $group): array {
                $first = $group->first();

                return [
                    'commercial_goal' => $first['commercial_goal'],
                    'currency' => $first['currency'],
                    'orders' => $group->pluck('order_id')->unique()->count(),
                    'attributed_revenue' => round((float) $group->sum('revenue'), 2),
                ];
            })
            ->sortByDesc(fn (array $row): array => [
                $row['attributed_revenue'],
                $row['orders'],
            ])
            ->take(10)
            ->values()
            ->all();
    }

    /** @param Collection<int,SocialSalesOrder> $orders @return list<array<string,mixed>> */
    private function topPublications(Collection $orders): array
    {
        return $orders
            ->flatMap(function (SocialSalesOrder $order): array {
                return $order->attributions
                    ->filter(fn ($a): bool => $a->publication !== null)
                    ->map(fn ($a): array => [
                        'publication_id' => $a->social_publication_id,
                        'permalink' => $a->publication?->permalink,
                        'published_at' => $a->publication?->published_at?->toIso8601String(),
                        'currency' => $order->currency,
                        'revenue' => (float) $a->attributed_revenue,
                        'order_id' => $order->id,
                    ])->all();
            })
            ->groupBy(fn (array $row): string =>
                $row['currency'].'|'.$row['publication_id']
            )
            ->map(function (Collection $group): array {
                $first = $group->first();

                return [
                    'publication_id' => $first['publication_id'],
                    'permalink' => $first['permalink'],
                    'published_at' => $first['published_at'],
                    'currency' => $first['currency'],
                    'orders' => $group->pluck('order_id')->unique()->count(),
                    'attributed_revenue' => round((float) $group->sum('revenue'), 2),
                ];
            })
            ->sortByDesc(fn (array $row): array => [
                $row['attributed_revenue'],
                $row['orders'],
            ])
            ->take(10)
            ->values()
            ->all();
    }
}
