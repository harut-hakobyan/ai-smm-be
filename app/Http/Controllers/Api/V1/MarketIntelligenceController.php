<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\MarketIntelligenceRun;
use App\Models\Tenant;
use App\Services\Social\ManageTenantMarketIntelligence;
use App\Services\Social\ResolveTenantSmmCapabilities;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class MarketIntelligenceController extends Controller
{
    public function show(
        Tenant $tenant,
        ResolveTenantSmmCapabilities $capabilities,
    ): JsonResponse {
        $settings = $tenant->settings()->firstOrCreate(
            ['tenant_id' => $tenant->id],
            [],
        );

        $resolved = $capabilities->resolve($tenant);

        $latest = MarketIntelligenceRun::query()
            ->where('tenant_id', $tenant->id)
            ->with([
                'sources' => fn ($query) => $query
                    ->latest('observed_at')
                    ->latest('id')
                    ->limit(20),
                'signals' => fn ($query) => $query
                    ->orderByDesc('confidence')
                    ->orderByDesc('score')
                    ->limit(20),
                'opportunities' => fn ($query) => $query
                    ->where('status', 'active')
                    ->orderByDesc('opportunity_score')
                    ->orderByDesc('confidence')
                    ->limit(20),
            ])
            ->latest('id')
            ->first();

        return response()->json([
            'data' => [
                'enabled' => ($resolved['stages']['market_intelligence'] ?? false) === true,
                'model' => (string) config(
                    'social.openai.market.model',
                    config('social.openai.director.model', 'gpt-5.6'),
                ),
                'policy' => [
                    'auto_refresh' => $settings->market_auto_refresh === true,
                    'refresh_interval_hours' => (int) $settings->market_refresh_interval_hours,
                    'country' => $settings->market_country,
                    'region' => $settings->market_region,
                    'city' => $settings->market_city,
                    'last_attempted_at' => $settings->market_last_attempted_at?->toIso8601String(),
                    'last_refreshed_at' => $settings->market_last_refreshed_at?->toIso8601String(),
                    'last_refresh_status' => $settings->market_last_refresh_status,
                    'last_refresh_error' => $settings->market_last_refresh_error,
                ],
                'latest_run' => $latest ? [
                    'id' => $latest->id,
                    'uuid' => $latest->uuid,
                    'status' => $latest->status,
                    'trigger' => $latest->trigger,
                    'market' => [
                        'country' => $latest->market_country,
                        'region' => $latest->market_region,
                        'city' => $latest->market_city,
                        'industry' => $latest->industry,
                        'category' => $latest->category,
                    ],
                    'counts' => [
                        'sources' => (int) $latest->sources_count,
                        'signals' => (int) $latest->signals_count,
                        'opportunities' => (int) $latest->opportunities_count,
                    ],
                    'confidence' => $latest->confidence,
                    'summary' => $latest->summary ?? [],
                    'error' => $latest->error,
                    'started_at' => $latest->started_at?->toIso8601String(),
                    'completed_at' => $latest->completed_at?->toIso8601String(),
                    'sources' => $latest->sources->map(static fn ($source): array => [
                        'id' => $source->id,
                        'type' => $source->source_type,
                        'name' => $source->source_name,
                        'url' => $source->source_url,
                        'title' => $source->title,
                        'published_at' => $source->published_at?->toIso8601String(),
                        'observed_at' => $source->observed_at?->toIso8601String(),
                        'credibility_score' => $source->credibility_score,
                    ])->values()->all(),
                    'signals' => $latest->signals->map(static fn ($signal): array => [
                        'id' => $signal->id,
                        'type' => $signal->signal_type,
                        'subject_key' => $signal->subject_key,
                        'title' => $signal->title,
                        'direction' => $signal->direction,
                        'score' => $signal->score,
                        'confidence' => $signal->confidence,
                        'insight' => $signal->insight,
                        'evidence_source_ids' => $signal->evidence_source_ids ?? [],
                        'expires_at' => $signal->expires_at?->toIso8601String(),
                    ])->values()->all(),
                    'opportunities' => $latest->opportunities->map(static fn ($opportunity): array => [
                        'id' => $opportunity->id,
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
                        'evidence' => $opportunity->evidence ?? [],
                        'constraints' => $opportunity->constraints ?? [],
                        'valid_until' => $opportunity->valid_until?->toIso8601String(),
                    ])->values()->all(),
                ] : null,
            ],
        ]);
    }

    public function refresh(
        Request $request,
        Tenant $tenant,
        ManageTenantMarketIntelligence $market,
    ): JsonResponse {
        $membership = $request->user()
            ->tenants()
            ->whereKey($tenant->id)
            ->first();

        abort_unless(
            in_array($membership?->pivot?->role, ['owner', 'admin'], true),
            403,
        );

        return response()->json([
            'data' => $market->refreshIfNeeded(
                $tenant,
                true,
                'dashboard',
            ),
        ]);
    }
}
