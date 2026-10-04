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
            ->with([
                'attributions.campaignItem',
                'attributions.publication',
                'attributions.paidGrowthExecution.package.draft.item',
                'attributions.paidGrowthExecution.latestPerformanceSnapshot',
            ])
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
            'paid_growth_attribution' => $this->paidGrowthAttribution($recognizedOrders),
            'measurement_readiness' => [
                'has_orders' => $orders->isNotEmpty(),
                'has_attributed_orders' => $attributions->isNotEmpty(),
                'has_reliable_attribution' => $reliable->isNotEmpty(),
                'has_paid_growth_attribution' => $attributions->contains(
                    static fn ($a): bool => $a->paid_growth_meta_execution_id !== null,
                ),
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

    /** @param Collection<int,SocialSalesOrder> $orders @return array<string,mixed> */
    private function paidGrowthAttribution(Collection $orders): array
    {
        $rows = $orders
            ->flatMap(function (SocialSalesOrder $order): array {
                return $order->attributions
                    ->filter(fn ($a): bool => $a->paidGrowthExecution !== null)
                    ->map(function ($a) use ($order): array {
                        $execution = $a->paidGrowthExecution;
                        $item = $execution?->package?->draft?->item;
                        $snapshot = $execution?->latestPerformanceSnapshot;

                        return [
                            'execution_id' => $execution?->id,
                            'campaign_id' => $execution?->campaign_id,
                            'ad_id' => $execution?->ad_id,
                            'plan_item_id' => $item?->id,
                            'product_name' => $item?->product_name,
                            'revenue_opportunity_id' => $item?->revenue_opportunity_id,
                            'currency' => $order->currency,
                            'revenue' => (float) $a->attributed_revenue,
                            'order_id' => $order->id,
                            'confidence' => $a->confidence,
                            'spend_currency' => $snapshot?->account_currency,
                            'spend' => $snapshot?->spend !== null
                                ? (float) $snapshot->spend
                                : null,
                            'observed_at' => $snapshot?->observed_at?->toIso8601String(),
                        ];
                    })->all();
            })
            ->filter(static fn (array $row): bool => $row['execution_id'] !== null)
            ->values();

        $grouped = $rows
            ->groupBy(fn (array $row): string =>
                $row['currency'].'|'.(string) $row['execution_id']
            )
            ->map(function (Collection $group): array {
                $first = $group->first();
                $revenue = round((float) $group->sum('revenue'), 2);
                $spendCurrency = collect($group->pluck('spend_currency'))
                    ->filter()
                    ->unique()
                    ->values();
                $spend = collect($group->pluck('spend'))
                    ->filter(static fn ($value): bool => is_numeric($value))
                    ->max();
                $sameCurrency = $spend !== null
                    && $spendCurrency->count() === 1
                    && strtoupper((string) $spendCurrency->first()) === strtoupper((string) $first['currency']);

                return [
                    'execution_id' => $first['execution_id'],
                    'campaign_id' => $first['campaign_id'],
                    'ad_id' => $first['ad_id'],
                    'plan_item_id' => $first['plan_item_id'],
                    'product_name' => $first['product_name'],
                    'revenue_opportunity_id' => $first['revenue_opportunity_id'],
                    'currency' => $first['currency'],
                    'orders' => $group->pluck('order_id')->unique()->count(),
                    'high_confidence_orders' => $group
                        ->where('confidence', 'high')
                        ->pluck('order_id')
                        ->unique()
                        ->count(),
                    'attributed_revenue' => $revenue,
                    'spend' => $sameCurrency ? round((float) $spend, 2) : null,
                    'measured_roas' => $sameCurrency && (float) $spend > 0
                        ? round($revenue / (float) $spend, 4)
                        : null,
                    'revenue_after_ad_spend_pre_cogs' => $sameCurrency
                        ? round($revenue - (float) $spend, 2)
                        : null,
                    'profit_ready' => false,
                    'profit_gap' => 'Verified product margin/COGS is required before this can be called profit.',
                    'last_performance_observed_at' => $group->pluck('observed_at')->filter()->max(),
                ];
            })
            ->sortByDesc(fn (array $row): array => [
                $row['attributed_revenue'],
                $row['orders'],
            ])
            ->values();

        return [
            'attributed_orders' => $rows->pluck('order_id')->unique()->count(),
            'executions_with_orders' => $grouped->count(),
            'top_executions' => $grouped->take(20)->all(),
            'rules' => [
                'attribution_is_evidence_based' => true,
                'customer_pii_excluded' => true,
                'revenue_after_spend_is_not_profit' => true,
                'verified_margin_required_for_profit' => true,
            ],
        ];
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
