<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\MarketIntelligenceRun;
use App\Models\MarketOpportunity;
use App\Models\Tenant;

final class BuildTenantMarketIntelligence
{
    /** @return array<string,mixed> */
    public function build(Tenant $tenant): array
    {
        $settings = $tenant->settings()->first();

        $enabled = config('social.openai.market.enabled') === true
            && filled(config('social.openai.api_key'))
            && ($settings?->agentEnabled('market_intelligence', true) ?? true);

        if (! $enabled) {
            return [
                'enabled' => false,
                'ready' => false,
                'reason' => 'Market Intelligence is disabled or unavailable for this tenant.',
                'reliable_signals' => [],
                'ad_ready_opportunities' => [],
                'exploratory_opportunities' => [],
            ];
        }

        $run = MarketIntelligenceRun::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'completed')
            ->with([
                'signals' => fn ($query) => $query
                    ->where(static fn ($q) => $q
                        ->whereNull('expires_at')
                        ->orWhere('expires_at', '>', now()))
                    ->orderByDesc('confidence')
                    ->orderByDesc('score')
                    ->limit(16),
                'opportunities' => fn ($query) => $query
                    ->where('status', 'active')
                    ->where(static fn ($q) => $q
                        ->whereNull('valid_until')
                        ->orWhere('valid_until', '>', now()))
                    ->orderByDesc('opportunity_score')
                    ->orderByDesc('confidence')
                    ->limit(12),
            ])
            ->latest('completed_at')
            ->latest('id')
            ->first();

        if (! $run) {
            return [
                'enabled' => true,
                'ready' => false,
                'reason' => 'No completed external market scan is available yet.',
                'market' => [
                    'country' => $settings?->market_country,
                    'region' => $settings?->market_region,
                    'city' => $settings?->market_city
                        ?: $tenant->businessProfile()->value('city'),
                ],
                'reliable_signals' => [],
                'ad_ready_opportunities' => [],
                'exploratory_opportunities' => [],
            ];
        }

        $ageHours = $run->completed_at
            ? (int) floor($run->completed_at->diffInHours(now(), true))
            : 9999;
        $freshnessScore = round(max(
            0.0,
            100.0 - (min(72, $ageHours) / 72.0 * 100.0),
        ), 2);
        $freshnessStatus = $ageHours <= 24
            ? 'fresh'
            : ($ageHours <= 72 ? 'aging' : 'stale');

        $signals = $run->signals
            ->filter(static fn ($signal): bool =>
                (float) ($signal->confidence ?? 0) >= 60
            )
            ->take(10)
            ->map(static fn ($signal): array => [
                'type' => $signal->signal_type,
                'subject_key' => $signal->subject_key,
                'title' => $signal->title,
                'direction' => $signal->direction,
                'score' => $signal->score,
                'confidence' => $signal->confidence,
                'insight' => $signal->insight,
                'evidence_source_ids' => $signal->evidence_source_ids ?? [],
                'expires_at' => $signal->expires_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        $opportunities = $run->opportunities
            ->map(fn (MarketOpportunity $opportunity): array =>
                $this->opportunityRow($opportunity)
            );

        return [
            'enabled' => true,
            'ready' => $signals !== [] || $opportunities->isNotEmpty(),
            'run_id' => $run->id,
            'run_uuid' => $run->uuid,
            'completed_at' => $run->completed_at?->toIso8601String(),
            'confidence' => $run->confidence,
            'evidence_freshness' => [
                'age_hours' => $ageHours,
                'score' => $freshnessScore,
                'status' => $freshnessStatus,
                'stale_after_hours' => 72,
            ],
            'market' => [
                'country' => $run->market_country,
                'region' => $run->market_region,
                'city' => $run->market_city,
                'industry' => $run->industry,
                'category' => $run->category,
            ],
            'summary' => $run->summary ?? [],
            'reliable_signals' => $signals,
            'ad_ready_opportunities' => $opportunities
                ->filter(static fn (array $row): bool =>
                    ($row['constraints']['ad_eligible'] ?? false) === true
                )
                ->take(6)
                ->values()
                ->all(),
            'exploratory_opportunities' => $opportunities
                ->reject(static fn (array $row): bool =>
                    ($row['constraints']['ad_eligible'] ?? false) === true
                )
                ->take(6)
                ->values()
                ->all(),
            'rules' => [
                'external_market_is_evidence_not_tenant_fact' => true,
                'ad_ready_requires_verified_tenant_product' => true,
                'ad_ready_requires_real_media_before_execution' => true,
                'never_invent_price_offer_stock_or_delivery' => true,
                'no_cross_tenant_private_data' => true,
                'orders_and_revenue_first' => true,
                'source_quality_weighted' => true,
                'market_evidence_stale_after_hours' => 72,
            ],
        ];
    }

    /** @return array<string,mixed> */
    private function opportunityRow(MarketOpportunity $opportunity): array
    {
        return [
            'uuid' => $opportunity->uuid,
            'type' => $opportunity->opportunity_type,
            'product_key' => $opportunity->product_key,
            'product_name' => $opportunity->product_name,
            'commercial_goal' => $opportunity->commercial_goal,
            'scores' => [
                'demand' => $opportunity->demand_score,
                'competition' => $opportunity->competition_score,
                'product_fit' => $opportunity->product_fit_score,
                'timing' => $opportunity->timing_score,
                'opportunity' => $opportunity->opportunity_score,
            ],
            'confidence' => $opportunity->confidence,
            'audience_hypothesis' => $opportunity->audience_hypothesis,
            'offer_hypothesis' => $opportunity->offer_hypothesis,
            'creative_hypothesis' => $opportunity->creative_hypothesis,
            'recommended_action' => $opportunity->recommended_action,
            'evidence' => array_slice(
                is_array($opportunity->evidence) ? $opportunity->evidence : [],
                0,
                8,
            ),
            'constraints' => $opportunity->constraints ?? [],
            'valid_until' => $opportunity->valid_until?->toIso8601String(),
        ];
    }
}
