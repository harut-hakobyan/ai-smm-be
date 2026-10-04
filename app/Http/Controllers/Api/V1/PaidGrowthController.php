<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Jobs\PlanTenantPaidGrowthJob;
use App\Models\MetaAdsConnection;
use App\Models\PaidGrowthPlan;
use App\Models\PaidGrowthRun;
use App\Models\Tenant;
use App\Services\Social\BuildConversationCommerceIntelligence;
use App\Services\Social\BuildPaidGrowthLearningIntelligence;
use App\Services\Social\ResolveTenantSmmCapabilities;
use App\Services\Social\SyncPaidGrowthHypothesisMemory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PaidGrowthController extends Controller
{
    public function show(
        Tenant $tenant,
        ResolveTenantSmmCapabilities $capabilities,
        BuildPaidGrowthLearningIntelligence $learning,
        SyncPaidGrowthHypothesisMemory $hypotheses,
        BuildConversationCommerceIntelligence $conversationCommerce,
    ): JsonResponse {
        $resolved = $capabilities->resolve($tenant);
        $paidGrowthLearning = $learning->build($tenant, 120);
        $hypothesisMemory = $hypotheses->build($tenant);
        $conversationCommerce = $conversationCommerce->build($tenant, 90);

        $latestRun = PaidGrowthRun::query()
            ->where('tenant_id', $tenant->id)
            ->latest('id')
            ->first();

        $plan = PaidGrowthPlan::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'active')
            ->with('items')
            ->latest('id')
            ->first();

        $metaAds = MetaAdsConnection::query()
            ->where('tenant_id', $tenant->id)
            ->first();

        $metaCapabilities = is_array($metaAds?->capabilities)
            ? $metaAds->capabilities
            : [];

        return response()->json([
            'data' => [
                'enabled' => ($resolved['stages']['paid_growth'] ?? false) === true,
                'execution_mode' => 'planning_only',
                'analysis_mode' => ($paidGrowthLearning['ready'] ?? false) === true
                    ? 'market_plus_first_party_learning'
                    : 'cold_start_market',
                'historical_private_data_used' => false,
                'real_money_execution_allowed' => false,
                'learning' => $paidGrowthLearning,
                'hypothesis_memory' => $hypothesisMemory,
                'conversation_commerce' => $conversationCommerce,
                'meta_ads_connection' => [
                    'configured' => config('social.meta_ads.enabled') === true
                        && filled(config('social.meta_ads.client_id'))
                        && filled(config('social.meta_ads.client_secret')),
                    'connected' => $metaAds !== null
                        && is_string($metaAds->access_token)
                        && trim($metaAds->access_token) !== '',
                    'status' => $metaAds?->status ?? 'disconnected',
                    'selected_ad_account' => $metaAds?->selected_ad_account_id ? [
                        'id' => $metaAds->selected_ad_account_id,
                        'name' => $metaAds->selected_ad_account_name,
                        'currency' => $metaAds->selected_ad_account_currency,
                        'timezone_name' => $metaAds->selected_ad_account_timezone,
                    ] : null,
                    'required_permissions_ready' => (
                        $metaCapabilities['required_permissions_ready'] ?? false
                    ) === true,
                    'execution_allowed' => false,
                    'reason' => $metaAds === null
                        ? 'Connect Meta Ads to verify ad-account access. Paid execution is still disabled.'
                        : ($metaAds->last_error
                            ?: 'Connection verified for planning. Paid execution is still disabled.'),
                ],
                'model' => (string) config(
                    'social.openai.paid_growth.model',
                    config('social.openai.director.model', 'gpt-5.6'),
                ),
                'latest_run' => $latestRun ? [
                    'id' => $latestRun->id,
                    'uuid' => $latestRun->uuid,
                    'status' => $latestRun->status,
                    'trigger' => $latestRun->trigger,
                    'request' => $latestRun->request ?? [],
                    'result' => $latestRun->result ?? [],
                    'error' => $latestRun->error,
                    'started_at' => $latestRun->started_at?->toIso8601String(),
                    'completed_at' => $latestRun->completed_at?->toIso8601String(),
                ] : null,
                'active_plan' => $plan ? $this->planRow($plan) : null,
            ],
        ]);
    }

    public function plan(
        Request $request,
        Tenant $tenant,
        ResolveTenantSmmCapabilities $capabilities,
    ): JsonResponse {
        $this->ensureCanManage($request, $tenant);

        $validated = $request->validate([
            'daily_test_budget' => [
                'sometimes',
                'nullable',
                'numeric',
                'min:0',
                'max:1000000000',
            ],
            'currency' => [
                'sometimes',
                'nullable',
                'string',
                'min:3',
                'max:8',
            ],
            'max_items' => [
                'sometimes',
                'integer',
                'min:1',
                'max:8',
            ],
        ]);

        $resolved = $capabilities->resolve($tenant);

        abort_unless(
            ($resolved['stages']['paid_growth'] ?? false) === true,
            422,
            'Paid Growth Agent is disabled or unavailable for this tenant.',
        );

        abort_unless(
            filled(config('social.openai.api_key')),
            422,
            'OpenAI API key is not configured.',
        );

        $running = PaidGrowthRun::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('status', ['queued', 'running'])
            ->latest('id')
            ->first();

        if ($running) {
            return response()->json(['data' => $running], 202);
        }

        $payload = [
            'daily_test_budget' => array_key_exists('daily_test_budget', $validated)
                ? $validated['daily_test_budget']
                : null,
            'currency' => isset($validated['currency'])
                ? strtoupper(trim((string) $validated['currency']))
                : null,
            'max_items' => (int) ($validated['max_items'] ?? 5),
            'trigger' => 'dashboard',
            'execution_mode' => 'planning_only',
            'analysis_mode' => 'cold_start_market',
        ];

        $run = PaidGrowthRun::query()->create([
            'tenant_id' => $tenant->id,
            'social_revenue_intelligence_run_id' => null,
            'status' => 'queued',
            'trigger' => 'dashboard',
            'request' => $payload,
        ]);

        PlanTenantPaidGrowthJob::dispatch(
            (int) $tenant->id,
            (int) $run->id,
        );

        return response()->json([
            'data' => [
                'id' => $run->id,
                'uuid' => $run->uuid,
                'status' => $run->status,
                'request' => $run->request,
            ],
        ], 202);
    }

    /** @return array<string,mixed> */
    private function planRow(PaidGrowthPlan $plan): array
    {
        $plan->loadMissing('items');

        return [
            'id' => $plan->id,
            'uuid' => $plan->uuid,
            'status' => $plan->status,
            'execution_mode' => $plan->execution_mode,
            'objective' => $plan->objective,
            'currency' => $plan->currency,
            'suggested_daily_test_budget' => $plan->suggested_daily_test_budget,
            'max_daily_budget_guardrail' => $plan->max_daily_budget_guardrail,
            'confidence' => $plan->confidence,
            'summary' => $plan->summary,
            'rules' => $plan->rules ?? [],
            'portfolio_intelligence' => data_get(
                $plan->rules,
                'portfolio_intelligence',
            ),
            'ad_director' => data_get(
                $plan->rules,
                'ad_director',
            ),
            'planned_at' => $plan->planned_at?->toIso8601String(),
            'items' => $plan->items->map(static fn ($item): array => [
                'id' => $item->id,
                'sequence' => $item->sequence,
                'market_opportunity_uuid' => $item->market_opportunity_uuid,
                'revenue_opportunity_id' => $item->revenue_opportunity_id,
                'product_key' => $item->product_key,
                'product_name' => $item->product_name,
                'commercial_goal' => $item->commercial_goal,
                'primary_kpi' => $item->primary_kpi,
                'audience_type' => $item->audience_type,
                'audience_hypothesis' => $item->audience_hypothesis,
                'audience_constraints' => $item->audience_constraints ?? [],
                'creative_asset_ids' => $item->creative_asset_ids ?? [],
                'creative_direction' => $item->creative_direction,
                'destination' => $item->destination,
                'optimization_goal' => $item->optimization_goal,
                'suggested_daily_budget' => $item->suggested_daily_budget,
                'budget_share_percent' => $item->budget_share_percent,
                'priority_score' => $item->priority_score,
                'confidence' => $item->confidence,
                'readiness' => $item->readiness,
                'evidence' => $item->evidence ?? [],
                'assumptions' => $item->assumptions ?? [],
                'safety_constraints' => $item->safety_constraints ?? [],
            ])->values()->all(),
        ];
    }

    private function ensureCanManage(Request $request, Tenant $tenant): void
    {
        $membership = $request->user()
            ->tenants()
            ->whereKey($tenant->id)
            ->first();

        abort_unless(
            in_array($membership?->pivot?->role, ['owner', 'admin'], true),
            403,
        );
    }
}
