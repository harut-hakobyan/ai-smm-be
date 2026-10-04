<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialInstagramSalesConversation;
use App\Models\Tenant;
use Illuminate\Support\Collection;

final class BuildConversationCommerceIntelligence
{
    /** @return array<string,mixed> */
    public function build(Tenant $tenant, int $days = 90): array
    {
        $days = max(7, min(365, $days));
        $rows = SocialInstagramSalesConversation::query()
            ->where('tenant_id', $tenant->id)
            ->where('last_activity_at', '>=', now()->subDays($days))
            ->latest('last_activity_at')
            ->limit(1000)
            ->get();

        $total = $rows->count();
        $qualified = $rows->filter(
            static fn (SocialInstagramSalesConversation $row): bool =>
                (int) ($row->quality_score ?? 0) >= 50,
        )->count();
        $highIntent = $rows->filter(
            static fn (SocialInstagramSalesConversation $row): bool =>
                (int) ($row->quality_score ?? 0) >= 70,
        )->count();
        $orders = $rows->where('status', 'order_placed')->count();
        $cancelled = $rows->where('status', 'cancelled')->count();
        $stalled = $rows->filter(static function (SocialInstagramSalesConversation $row): bool {
            return in_array($row->status, ['lead', 'high_intent', 'order_candidate'], true)
                && $row->social_sales_order_id === null
                && $row->last_activity_at !== null
                && $row->last_activity_at->lte(now()->subHours(72));
        });

        $explicitLosses = $rows->filter(
            static fn (SocialInstagramSalesConversation $row): bool =>
                filled($row->last_lost_sale_reason)
                && in_array($row->lost_sale_confidence, ['medium', 'high'], true),
        );
        $lossBase = $explicitLosses->count() + $stalled->count();
        $lostReasons = $explicitLosses
            ->groupBy('last_lost_sale_reason')
            ->map(static function (Collection $group, string $reason) use ($lossBase): array {
                $count = $group->count();
                return [
                    'reason' => $reason,
                    'count' => $count,
                    'share_percent' => $lossBase > 0
                        ? round(($count / $lossBase) * 100, 2)
                        : 0.0,
                    'high_confidence' => $group->where('lost_sale_confidence', 'high')->count(),
                    'evidence_level' => $count >= 5
                        ? 'strong_internal_signal'
                        : ($count >= 2 ? 'directional' : 'weak_signal'),
                ];
            })
            ->sortByDesc('count')
            ->values();

        if ($stalled->isNotEmpty()) {
            $lostReasons->push([
                'reason' => 'stalled_without_order',
                'count' => $stalled->count(),
                'share_percent' => $lossBase > 0
                    ? round(($stalled->count() / $lossBase) * 100, 2)
                    : 0.0,
                'high_confidence' => 0,
                'evidence_level' => $stalled->count() >= 5
                    ? 'strong_internal_signal'
                    : ($stalled->count() >= 2 ? 'directional' : 'weak_signal'),
            ]);
        }

        $qualityBands = $rows
            ->groupBy(static fn (SocialInstagramSalesConversation $row): string =>
                (string) ($row->quality_band ?: 'unknown')
            )
            ->map(static fn (Collection $group): int => $group->count())
            ->sortDesc()
            ->all();

        $topIntents = $rows
            ->filter(static fn (SocialInstagramSalesConversation $row): bool =>
                filled($row->latest_intent)
            )
            ->groupBy('latest_intent')
            ->map(static fn (Collection $group, string $intent): array => [
                'intent' => $intent,
                'count' => $group->count(),
                'qualified' => $group->filter(
                    static fn (SocialInstagramSalesConversation $row): bool =>
                        (int) ($row->quality_score ?? 0) >= 50,
                )->count(),
                'orders' => $group->where('status', 'order_placed')->count(),
            ])
            ->sortByDesc('count')
            ->take(10)
            ->values()
            ->all();

        return [
            'window_days' => $days,
            'ready' => $total >= 5,
            'conversations' => $total,
            'qualified_conversations' => $qualified,
            'high_intent_conversations' => $highIntent,
            'orders_placed' => $orders,
            'cancelled' => $cancelled,
            'stalled_without_order' => $stalled->count(),
            'average_quality_score' => $total > 0
                ? round((float) $rows->avg(fn ($row) => (int) ($row->quality_score ?? 0)), 2)
                : null,
            'qualified_rate_percent' => $total > 0
                ? round(($qualified / $total) * 100, 2)
                : 0.0,
            'high_intent_rate_percent' => $total > 0
                ? round(($highIntent / $total) * 100, 2)
                : 0.0,
            'conversation_to_order_percent' => $total > 0
                ? round(($orders / $total) * 100, 2)
                : 0.0,
            'qualified_to_order_percent' => $qualified > 0
                ? round(($orders / $qualified) * 100, 2)
                : 0.0,
            'quality_bands' => $qualityBands,
            'lost_sale_reasons' => $lostReasons
                ->sortByDesc('count')
                ->values()
                ->take(12)
                ->all(),
            'top_intents' => $topIntents,
            'rules' => [
                'aggregate_only_for_ads' => true,
                'raw_dm_text_excluded' => true,
                'customer_identity_excluded' => true,
                'no_demographic_inference' => true,
                'explicit_loss_reason_required' => true,
                'stalled_without_order_is_not_a_causal_reason' => true,
            ],
        ];
    }
}
