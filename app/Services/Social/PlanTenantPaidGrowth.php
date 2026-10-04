<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\BusinessKnowledgeItem;
use App\Models\MarketIntelligenceRun;
use App\Models\MetaAdsConnection;
use App\Models\PaidGrowthPlan;
use App\Models\PaidGrowthPlanItem;
use App\Models\PaidGrowthRun;
use App\Models\SocialSourceAsset;
use App\Models\Tenant;
use App\Services\OpenAI\OpenAiStructuredResponsesClient;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class PlanTenantPaidGrowth
{
    public function __construct(
        private readonly OpenAiStructuredResponsesClient $openai,
        private readonly BuildTenantSmmBriefing $briefing,
        private readonly BuildTenantMarketIntelligence $market,
        private readonly RefreshTenantMarketIntelligence $marketRefresh,
        private readonly BuildPaidGrowthLearningIntelligence $paidLearning,
        private readonly SyncPaidGrowthHypothesisMemory $hypotheses,
        private readonly BuildConversationCommerceIntelligence $conversationCommerce,
        private readonly BuildPaidGrowthCounterfactualCritic $counterfactualCritic,
        private readonly BuildPaidGrowthPortfolioIntelligence $portfolio,
        private readonly BuildPaidGrowthAdDirector $adDirector,
    ) {}

    /**
     * @param array{
     *   daily_test_budget?:float|int|null,
     *   currency?:string|null,
     *   max_items?:int|null
     * } $request
     */
    public function plan(
        Tenant $tenant,
        array $request = [],
        string $trigger = 'manual',
        ?PaidGrowthRun $existingRun = null,
    ): PaidGrowthPlan {
        $marketRun = MarketIntelligenceRun::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'completed')
            ->latest('completed_at')
            ->latest('id')
            ->first();

        $metaConnection = MetaAdsConnection::query()
            ->where('tenant_id', $tenant->id)
            ->first();

        $metaCapabilities = is_array($metaConnection?->capabilities)
            ? $metaConnection->capabilities
            : [];

        $metaConnectionReady = $metaConnection?->status === 'active'
            && filled($metaConnection->selected_ad_account_id)
            && ($metaCapabilities['required_permissions_ready'] ?? false) === true;

        $verifiedProducts = BusinessKnowledgeItem::query()
            ->where('tenant_id', $tenant->id)
            ->where('active', true)
            ->whereNotNull('verified_at')
            ->whereIn('kind', ['product', 'service'])
            ->latest('verified_at')
            ->limit(100)
            ->get(['id', 'kind', 'title', 'content', 'metadata', 'verified_at']);

        $assets = SocialSourceAsset::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'active')
            ->where('ai_enabled', true)
            ->latest('id')
            ->limit(200)
            ->get();

        $dailyBudget = isset($request['daily_test_budget'])
            && is_numeric($request['daily_test_budget'])
                ? round(max(0.0, (float) $request['daily_test_budget']), 2)
                : null;

        $currency = strtoupper(trim((string) ($request['currency'] ?? '')));
        $currency = $currency !== '' ? Str::limit($currency, 8, '') : null;
        $maxItems = max(1, min(8, (int) ($request['max_items'] ?? 5)));

        $context = $this->briefing->build($tenant, 90);
        $market = $this->market->build($tenant);

        if (($market['ready'] ?? false) !== true || $this->marketIsStale($market)) {
            $this->marketRefresh->refresh($tenant, 'paid_growth_cold_start');

            $marketRun = MarketIntelligenceRun::query()
                ->where('tenant_id', $tenant->id)
                ->where('status', 'completed')
                ->latest('completed_at')
                ->latest('id')
                ->first();

            $market = $this->market->build($tenant);
        }

        if (($market['ready'] ?? false) !== true) {
            throw new RuntimeException(
                'Cold-start Ads Intelligence needs a completed external market scan before it can recommend Meta fields.',
            );
        }

        $paidGrowthLearning = $this->paidLearning->build($tenant, 120);
        $hypothesisMemory = $this->hypotheses->build($tenant);
        $conversationCommerce = $this->conversationCommerce->build($tenant, 90);
        $analysisMode = ($paidGrowthLearning['ready'] ?? false) === true
            ? 'market_plus_first_party_learning'
            : 'cold_start_market';

        $marketSources = $marketRun?->sources()
            ->get([
                'id',
                'source_type',
                'source_name',
                'source_url',
                'title',
                'credibility_score',
            ]) ?? collect();

        $run = $existingRun ?? new PaidGrowthRun();
        $run->forceFill([
            'tenant_id' => $tenant->id,
            'social_revenue_intelligence_run_id' => null,
            'market_intelligence_run_id' => $marketRun?->id,
            'status' => 'running',
            'trigger' => Str::limit($trigger, 32, ''),
            'request' => [
                'daily_test_budget' => $dailyBudget,
                'currency' => $currency,
                'max_items' => $maxItems,
                'execution_mode' => 'planning_only',
                'analysis_mode' => $analysisMode,
            ],
            'context_snapshot' => [
                'analysis_mode' => $analysisMode,
                'market_run_id' => $marketRun?->id,
                'verified_products' => $verifiedProducts->map(
                    static fn (BusinessKnowledgeItem $item): array => [
                        'id' => $item->id,
                        'kind' => $item->kind,
                        'title' => $item->title,
                        'verified_at' => $item->verified_at?->toIso8601String(),
                    ],
                )->values()->all(),
                'market_ready' => $market['ready'] ?? false,
                'market_completed_at' => $market['completed_at'] ?? null,
                'paid_growth_learning_ready' => $paidGrowthLearning['ready'] ?? false,
                'paid_growth_learning_measured_executions' => $paidGrowthLearning['measured_executions'] ?? 0,
                'hypothesis_memory_total' => $hypothesisMemory['total'] ?? 0,
                'conversation_commerce_ready' => $conversationCommerce['ready'] ?? false,
                'conversation_commerce_conversations' => $conversationCommerce['conversations'] ?? 0,
                'historical_private_data_used' => false,
                'aggregated_paid_performance_used' => ($paidGrowthLearning['ready'] ?? false) === true,
                'ignored_for_cold_start' => [
                    'past_orders',
                    'historical_product_sales',
                    'instagram_dms_and_leads',
                    'repeat_buyers',
                    'historical_audience_performance',
                ],
            ],
            'error' => null,
            'started_at' => now(),
            'completed_at' => null,
        ])->save();

        try {
            $decoded = $this->openai->generate(
                'tenant_paid_growth_plan',
                $this->schema(),
                $this->instructions(),
                [
                    'business' => $context['business'] ?? [],
                    'verified_products_and_services' => $verifiedProducts->map(
                        static fn (BusinessKnowledgeItem $item): array => [
                            'id' => $item->id,
                            'kind' => $item->kind,
                            'title' => $item->title,
                            'content' => Str::limit(trim((string) $item->content), 900, ''),
                            'metadata' => $item->metadata ?? [],
                        ],
                    )->values()->all(),
                    'analysis_date' => now($tenant->timezone)->toDateString(),
                    'analysis_mode' => $analysisMode,
                    'external_market_intelligence' => $market,
                    'paid_growth_learning' => $paidGrowthLearning,
                    'hypothesis_memory' => $hypothesisMemory,
                    'conversation_commerce_intelligence' => $conversationCommerce,
                    'external_market_sources' => $marketSources->map(
                        static fn ($source): array => [
                            'id' => $source->id,
                            'source_type' => $source->source_type,
                            'domain' => $source->source_name,
                            'url' => $source->source_url,
                            'title' => $source->title,
                            'credibility_score' => $source->credibility_score,
                        ],
                    )->values()->all(),
                    'available_paid_creative_assets' => $this->assetRows($assets),
                    'cold_start_policy' => [
                        'use_past_orders' => false,
                        'use_historical_product_sales' => false,
                        'use_raw_instagram_dms_or_customer_profiles' => false,
                        'use_aggregate_conversation_commerce' => ($conversationCommerce['ready'] ?? false) === true,
                        'use_repeat_buyers' => false,
                        'use_historical_audience_performance' => false,
                        'use_aggregated_paid_growth_performance' => ($paidGrowthLearning['ready'] ?? false) === true,
                        'allowed_evidence' => [
                            'current_external_market_research',
                            'current_verified_business_knowledge',
                            'current_media_library_visual_analysis',
                            'current_date_seasonality_and_occasions',
                            'aggregated_first_party_paid_performance_when_ready',
                            'privacy_safe_aggregate_conversation_quality_when_ready',
                            'privacy_safe_aggregate_lost_sale_reasons_when_ready',
                        ],
                    ],
                    'planning_constraints' => [
                        'execution_mode' => 'planning_only',
                        'max_items' => $maxItems,
                        'daily_test_budget' => $dailyBudget,
                        'currency' => $currency,
                        'allowed_audience_types' => [
                            'broad_acquisition',
                        ],
                        'allowed_destinations' => [
                            'website',
                            'instagram_dm',
                            'landing_page',
                        ],
                        'allowed_optimization_goals' => [
                            'purchase',
                            'conversion',
                            'qualified_lead',
                            'messaging_conversation',
                        ],
                        'meta_ads_connection_available' => $metaConnectionReady,
                        'meta_ad_account' => $metaConnectionReady ? [
                            'id' => $metaConnection?->selected_ad_account_id,
                            'currency' => $metaConnection?->selected_ad_account_currency,
                            'timezone' => $metaConnection?->selected_ad_account_timezone,
                        ] : null,
                        'customer_list_available' => false,
                        'website_pixel_verified' => false,
                        'cold_start_market_only' => true,
                        'require_field_level_reasoning' => true,
                        'require_field_level_evidence' => true,
                        'require_field_level_confidence' => true,
                        'require_alternative_test_for_each_field' => true,
                        'human_approval_required' => true,
                        'real_money_execution_allowed' => false,
                    ],
                ],
                (string) config(
                    'social.openai.paid_growth.model',
                    config('social.openai.director.model', 'gpt-5.6'),
                ),
                'high',
                (int) config('social.openai.paid_growth.max_output_tokens', 20000),
                (int) config('social.openai.paid_growth.timeout_seconds', 240),
            );

            return $this->persist(
                $tenant,
                $run,
                $decoded,
                $verifiedProducts,
                $assets,
                $dailyBudget,
                $currency,
                $maxItems,
                $metaConnectionReady,
                $market,
                $marketSources,
                $paidGrowthLearning,
                $conversationCommerce,
            );
        } catch (Throwable $exception) {
            $run->forceFill([
                'status' => 'failed',
                'error' => Str::limit($exception->getMessage(), 4000, ''),
                'completed_at' => now(),
            ])->save();

            throw $exception;
        }
    }

    /**
     * @param Collection<int,BusinessKnowledgeItem> $verifiedProducts
     * @param Collection<int,SocialSourceAsset> $assets
     * @param Collection<int,mixed> $marketSources
     */
    private function persist(
        Tenant $tenant,
        PaidGrowthRun $run,
        array $decoded,
        Collection $verifiedProducts,
        Collection $assets,
        ?float $dailyBudget,
        ?string $currency,
        int $maxItems,
        bool $metaConnectionReady,
        array $market,
        Collection $marketSources,
        array $paidGrowthLearning,
        array $conversationCommerce,
    ): PaidGrowthPlan {
        $items = is_array($decoded['items'] ?? null)
            ? array_slice($decoded['items'], 0, $maxItems)
            : [];

        if ($items === []) {
            throw new RuntimeException(
                'Paid Growth Agent returned no commercially usable planning items.',
            );
        }

        $verifiedTitles = $verifiedProducts
            ->pluck('title')
            ->filter()
            ->map(static fn ($title): string => mb_strtolower(trim((string) $title))
            )
            ->values();

        $assetMap = $assets->keyBy('id');

        $eligibleItems = collect($items)
            ->filter(function ($candidate) use ($verifiedTitles, $assetMap): bool {
                if (! is_array($candidate)) {
                    return false;
                }

                $productName = trim((string) ($candidate['product_name'] ?? ''));
                if ($productName === '') {
                    return false;
                }

                if ($this->verifiedProductMatch($productName, $verifiedTitles)) {
                    return true;
                }

                $candidateAssetIds = collect(
                    (array) ($candidate['creative_asset_ids'] ?? []),
                )
                    ->filter(static fn ($id): bool => is_numeric($id))
                    ->map(static fn ($id): int => (int) $id)
                    ->filter(fn (int $id): bool => $assetMap->has($id))
                    ->values()
                    ->all();

                return $this->mediaProductMatch(
                    $productName,
                    $candidateAssetIds,
                    $assetMap,
                );
            })
            ->values();

        if ($eligibleItems->isEmpty()) {
            throw new RuntimeException(
                'Paid Growth Agent produced no items grounded in verified tenant products or current tenant media.',
            );
        }

        $rawShares = $eligibleItems->map(
            fn (array $candidate): float =>
                $this->score($candidate['budget_share_percent'] ?? null) ?? 0.0,
        );
        $shareTotal = (float) $rawShares->sum();

        return DB::transaction(function () use (
            $tenant,
            $run,
            $decoded,
            $eligibleItems,
            $rawShares,
            $shareTotal,
            $verifiedTitles,
            $assetMap,
            $dailyBudget,
            $currency,
            $metaConnectionReady,
            $market,
            $marketSources,
            $paidGrowthLearning,
            $conversationCommerce,
        ): PaidGrowthPlan {
            PaidGrowthPlan::query()
                ->where('tenant_id', $tenant->id)
                ->where('status', 'active')
                ->update(['status' => 'retired']);

            $planConfidence = $this->score($decoded['confidence'] ?? null);
            $plan = PaidGrowthPlan::query()->create([
                'tenant_id' => $tenant->id,
                'paid_growth_run_id' => $run->id,
                'status' => 'active',
                'execution_mode' => 'planning_only',
                'objective' => 'orders',
                'currency' => $currency,
                'suggested_daily_test_budget' => $dailyBudget,
                'max_daily_budget_guardrail' => $dailyBudget,
                'confidence' => $planConfidence,
                'summary' => Str::limit(
                    trim((string) ($decoded['summary'] ?? '')),
                    5000,
                    '',
                ) ?: null,
                'rules' => [
                    'planning_only' => true,
                    'real_money_execution_allowed' => false,
                    'human_approval_required' => true,
                    'meta_ads_connection_required' => true,
                    'meta_ads_connection_ready' => $metaConnectionReady,
                    'verified_tenant_product_required' => true,
                    'real_tenant_media_required' => true,
                    'sensitive_targeting_forbidden' => true,
                    'cross_tenant_private_data_forbidden' => true,
                    'budget_amount_only_from_user_guardrail' => true,
                    'analysis_mode_external_first' => true,
                    'aggregated_paid_learning_ready' => ($paidGrowthLearning['ready'] ?? false) === true,
                    'aggregated_conversation_commerce_ready' => ($conversationCommerce['ready'] ?? false) === true,
                    'raw_customer_conversations_forbidden_in_ads_context' => true,
                    'historical_private_data_ignored' => true,
                    'portfolio_budget_rebalanced_by_expected_value_and_exploration' => true,
                    'prelaunch_decision_quality_enabled' => true,
                    'counterfactual_critic_enabled' => true,
                    'media_observed_products_allowed_for_planning' => true,
                    'product_availability_must_be_confirmed_before_activation' => true,
                    'market_evidence_required' => true,
                    'external_age_research_required_for_age_narrowing' => true,
                ],
                'planned_at' => now(),
            ]);

            $saved = 0;

            foreach ($eligibleItems as $candidateIndex => $candidate) {
                $productName = trim((string) ($candidate['product_name'] ?? ''));

                $assetIds = collect((array) ($candidate['creative_asset_ids'] ?? []))
                    ->filter(static fn ($id): bool => is_numeric($id))
                    ->map(static fn ($id): int => (int) $id)
                    ->filter(static fn (int $id): bool => $id > 0)
                    ->unique()
                    ->filter(fn (int $id): bool => $assetMap->has($id))
                    ->take(4)
                    ->values()
                    ->all();

                $rawShare = (float) ($rawShares[$candidateIndex] ?? 0.0);
                $share = $shareTotal > 0
                    ? round(($rawShare / $shareTotal) * 100.0, 2)
                    : round(100.0 / max(1, $eligibleItems->count()), 2);
                $itemBudget = $dailyBudget !== null
                    ? round($dailyBudget * ($share / 100.0), 2)
                    : null;

                $audienceType = 'broad_acquisition';

                $requirements = $this->audienceRequirements($audienceType);
                $productAudienceIntelligence = $this->productAudienceIntelligence(
                    $productName,
                    $candidate,
                    $market,
                );
                $competitorIntelligence = $this->competitorIntelligence(
                    $productName,
                    $candidate,
                    $market,
                );
                $occasionIntelligence = $this->productOccasionIntelligence(
                    $productName,
                    $candidate,
                    $market,
                );
                $creativeAudienceIntelligence = $this->creativeAudienceIntelligence(
                    $assetIds,
                    $assetMap,
                    $productName,
                    $candidate,
                    $productAudienceIntelligence,
                    $occasionIntelligence,
                );
                if (($creativeAudienceIntelligence['ready'] ?? false) === true
                    && (float) ($creativeAudienceIntelligence['best_match_score'] ?? 0) >= 60
                    && ! empty($creativeAudienceIntelligence['recommended_asset_ids'])) {
                    $assetIds = collect($creativeAudienceIntelligence['recommended_asset_ids'])
                        ->filter(static fn ($id): bool => is_numeric($id))
                        ->map(static fn ($id): int => (int) $id)
                        ->filter(fn (int $id): bool => $assetMap->has($id))
                        ->take(4)
                        ->values()
                        ->all();
                }
                $normalizedMetaFields = $this->normalizeMetaFieldRecommendations(
                    $tenant,
                    is_array($candidate['meta_field_recommendations'] ?? null)
                        ? $candidate['meta_field_recommendations']
                        : [],
                    $market,
                    $marketSources,
                    $assetIds,
                    $assetMap,
                    $dailyBudget,
                    $metaConnectionReady,
                    $paidGrowthLearning,
                );
                $readiness = $assetIds === []
                    ? 'waiting_for_asset'
                    : (! $metaConnectionReady
                        ? 'needs_meta_capability'
                        : ($requirements['external_capability_required']
                            ? 'needs_meta_capability'
                            : 'planning_only'));
                $specialistCouncil = $this->specialistCouncil(
                    $normalizedMetaFields,
                    $productAudienceIntelligence,
                    $competitorIntelligence,
                    $occasionIntelligence,
                    $creativeAudienceIntelligence,
                    $paidGrowthLearning,
                    $conversationCommerce,
                    $dailyBudget,
                    $metaConnectionReady,
                );
                $decisionQuality = $this->decisionQuality(
                    $normalizedMetaFields,
                    $productAudienceIntelligence,
                    $competitorIntelligence,
                    $occasionIntelligence,
                    $creativeAudienceIntelligence,
                    $paidGrowthLearning,
                    $specialistCouncil,
                    $market,
                    $readiness,
                    $dailyBudget,
                    $metaConnectionReady,
                );
                $productKey = Str::limit(Str::slug($productName, '_'), 191, '') ?: null;
                $counterfactualCritic = $this->counterfactualCritic->review([
                    'product_key' => $productKey,
                    'meta_fields' => $normalizedMetaFields,
                    'decision_quality' => $decisionQuality,
                    'specialist_council' => $specialistCouncil,
                    'product_audience' => $productAudienceIntelligence,
                    'competitor_intelligence' => $competitorIntelligence,
                    'occasion_intelligence' => $occasionIntelligence,
                    'creative_audience_intelligence' => $creativeAudienceIntelligence,
                    'paid_growth_learning' => $paidGrowthLearning,
                    'hypothesis_memory' => $hypothesisMemory,
                    'conversation_commerce' => $conversationCommerce,
                    'readiness' => $readiness,
                    'daily_budget' => $dailyBudget,
                    'meta_connection_ready' => $metaConnectionReady,
                ]);

                PaidGrowthPlanItem::query()->create([
                    'tenant_id' => $tenant->id,
                    'paid_growth_plan_id' => $plan->id,
                    'sequence' => $saved + 1,
                    'market_opportunity_uuid' => Str::limit(
                        trim((string) ($candidate['market_opportunity_uuid'] ?? '')),
                        36,
                        '',
                    ) ?: null,
                    'revenue_opportunity_id' => Str::limit(
                        trim((string) ($candidate['revenue_opportunity_id'] ?? '')),
                        191,
                        '',
                    ) ?: null,
                    'product_key' => $productKey,
                    'product_name' => Str::limit($productName, 300, ''),
                    'commercial_goal' => $this->enum(
                        $candidate['commercial_goal'] ?? null,
                        [
                            'direct_order',
                            'qualified_dm',
                            'website_order',
                            'repeat_order',
                            'upsell',
                            'product_discovery',
                        ],
                        'direct_order',
                    ),
                    'primary_kpi' => $this->enum(
                        $candidate['primary_kpi'] ?? null,
                        [
                            'orders',
                            'revenue',
                            'qualified_dms',
                            'website_conversions',
                            'repeat_orders',
                            'purchase_intent',
                        ],
                        'orders',
                    ),
                    'audience_type' => $audienceType,
                    'audience_hypothesis' => Str::limit(
                        trim((string) ($candidate['audience_hypothesis'] ?? '')),
                        5000,
                        '',
                    ),
                    'audience_constraints' => [
                        'analysis_mode' => ($paidGrowthLearning['ready'] ?? false) === true
                            ? 'market_plus_first_party_learning'
                            : 'cold_start_market',
                        'historical_private_data_used' => false,
                        'aggregated_paid_performance_used' => ($paidGrowthLearning['ready'] ?? false) === true,
                        'product_source' => $this->verifiedProductMatch(
                            $productName,
                            $verifiedTitles,
                        ) ? 'verified_business_knowledge' : 'observed_current_media',
                        'commercial_segment_only' => true,
                        'sensitive_traits_forbidden' => true,
                        'named_person_targeting_forbidden' => true,
                        'requirements' => $requirements,
                        'geography' => is_array($candidate['geography'] ?? null)
                            ? $candidate['geography']
                            : [],
                        'exclusions' => is_array($candidate['exclusions'] ?? null)
                            ? array_slice($candidate['exclusions'], 0, 10)
                            : [],
                        'product_audience_intelligence' => $productAudienceIntelligence,
                        'competitor_intelligence' => $competitorIntelligence,
                        'occasion_intelligence' => $occasionIntelligence,
                        'creative_audience_intelligence' => $creativeAudienceIntelligence,
                        'specialist_council' => $specialistCouncil,
                        'decision_quality' => $decisionQuality,
                        'counterfactual_critic' => $counterfactualCritic,
                        'ai_proposed_budget_share_percent' => $share,
                        'meta_field_recommendations' => $normalizedMetaFields,
                        'experiment_design' => is_array(
                            $candidate['experiment_design'] ?? null,
                        ) ? $candidate['experiment_design'] : [],
                    ],
                    'creative_asset_ids' => $assetIds,
                    'creative_direction' => Str::limit(
                        trim((string) ($candidate['creative_direction'] ?? '')),
                        5000,
                        '',
                    ),
                    'destination' => $this->enum(
                        $candidate['destination'] ?? null,
                        ['website', 'instagram_dm', 'landing_page'],
                        'website',
                    ),
                    'optimization_goal' => $this->enum(
                        $candidate['optimization_goal'] ?? null,
                        [
                            'purchase',
                            'conversion',
                            'qualified_lead',
                            'messaging_conversation',
                        ],
                        'purchase',
                    ),
                    'suggested_daily_budget' => $itemBudget,
                    'budget_share_percent' => $share,
                    'priority_score' => $this->blendedPriorityScore(
                        $this->score($candidate['priority_score'] ?? null) ?? 0.0,
                        $productAudienceIntelligence['best_opportunity_score'] ?? null,
                    ),
                    'confidence' => $this->score(
                        $candidate['confidence'] ?? null,
                    ) ?? 0.0,
                    'readiness' => $readiness,
                    'evidence' => array_slice(
                        is_array($candidate['evidence'] ?? null)
                            ? $candidate['evidence']
                            : [],
                        0,
                        10,
                    ),
                    'assumptions' => array_slice(
                        is_array($candidate['assumptions'] ?? null)
                            ? $candidate['assumptions']
                            : [],
                        0,
                        10,
                    ),
                    'safety_constraints' => [
                        'planning_only' => true,
                        'requires_human_approval' => true,
                        'requires_meta_ads_connection' => true,
                        'requires_verified_tenant_product_before_activation' => true,
                        'media_observed_product_allowed_for_planning' => true,
                        'requires_real_tenant_media' => true,
                        'requires_product_availability_confirmation_before_activation' => true,
                        'no_sensitive_targeting' => true,
                        'no_cross_tenant_private_data' => true,
                        'no_invented_price_offer_stock_or_delivery' => true,
                        'counterfactual_critic_reviewed' => true,
                        'counterfactual_critic_requires_resolution' => in_array(
                            $counterfactualCritic['verdict'] ?? 'approve_with_test',
                            ['research_first', 'block'],
                            true,
                        ),
                    ],
                ]);

                $saved++;
            }

            $hypothesisSync = $this->hypotheses->sync($tenant, $plan, $paidGrowthLearning);
            $portfolioIntelligence = $this->portfolio->apply(
                $tenant,
                $plan,
                $paidGrowthLearning,
                $dailyBudget,
                $currency,
            );
            $adDirector = $this->adDirector->apply(
                $tenant,
                $plan,
                $paidGrowthLearning,
                $hypothesisMemory,
                $conversationCommerce,
                $dailyBudget,
                $metaConnectionReady,
            );

            $run->forceFill([
                'status' => 'completed',
                'result' => [
                    'plan_uuid' => $plan->uuid,
                    'items' => $saved,
                    'summary' => $plan->summary,
                    'confidence' => $plan->confidence,
                    'execution_mode' => 'planning_only',
                    'hypothesis_memory_sync' => $hypothesisSync,
                    'portfolio_intelligence' => $portfolioIntelligence,
                    'ad_director' => $adDirector,
                ],
                'completed_at' => now(),
            ])->save();

            return $plan->load('items');
        });
    }

    /** @return list<array<string,mixed>> */
    private function assetRows(Collection $assets): array
    {
        return $assets
            ->take(80)
            ->map(static function (SocialSourceAsset $asset): array {
                $metadata = is_array($asset->metadata) ? $asset->metadata : [];
                $image = is_array($metadata['image_profile'] ?? null)
                    ? $metadata['image_profile']
                    : [];
                $video = is_array($metadata['video_profile'] ?? null)
                    ? $metadata['video_profile']
                    : [];

                return [
                    'asset_id' => $asset->id,
                    'asset_type' => $asset->asset_type,
                    'title' => $asset->title,
                    'alt_text' => $asset->alt_text,
                    'tags' => array_slice(
                        is_array($asset->tags) ? $asset->tags : [],
                        0,
                        12,
                    ),
                    'summary' => $image['summary'] ?? $video['summary'] ?? null,
                    'domain_summary' => $image['domain_summary']
                        ?? $video['domain_summary']
                        ?? null,
                    'business_entities' => $image['business_entities']
                        ?? $video['business_entities']
                        ?? [],
                    'business_attributes' => $image['business_attributes']
                        ?? $video['business_attributes']
                        ?? [],
                    'occasion_fit' => $image['occasion_fit']
                        ?? $video['occasion_fit']
                        ?? [],
                    'profile_confidence' => $image['confidence']
                        ?? $video['confidence']
                        ?? null,
                ];
            })
            ->values()
            ->all();
    }

    /** @return array<string,mixed> */
    private function schema(): array
    {
        $fieldRecommendation = [
            'type' => 'object',
            'properties' => [
                'value' => ['type' => 'string'],
                'reason' => ['type' => 'string'],
                'evidence' => [
                    'type' => 'array',
                    'minItems' => 1,
                    'maxItems' => 5,
                    'items' => ['type' => 'string'],
                ],
                'confidence' => [
                    'type' => 'number',
                    'minimum' => 0,
                    'maximum' => 100,
                ],
                'verification_level' => [
                    'type' => 'string',
                    'enum' => ['verified', 'directional', 'hypothesis', 'blocked'],
                ],
                'verification_basis' => [
                    'type' => 'array',
                    'maxItems' => 6,
                    'items' => [
                        'type' => 'string',
                        'enum' => [
                            'external_market',
                            'tenant_verified',
                            'meta_capability',
                            'real_asset',
                            'user_constraint',
                            'seasonality',
                            'first_party_performance',
                        ],
                    ],
                ],
                'evidence_urls' => [
                    'type' => 'array',
                    'maxItems' => 8,
                    'items' => ['type' => 'string'],
                ],
                'source_types' => [
                    'type' => 'array',
                    'maxItems' => 8,
                    'items' => [
                        'type' => 'string',
                        'enum' => [
                            'platform_official',
                            'social_platform_statistics',
                            'market_research',
                            'ecommerce_research',
                            'gifting_research',
                            'competitor_public',
                            'industry_report',
                            'tenant_fact',
                            'meta_capability',
                            'media_analysis',
                            'user_constraint',
                            'calendar_event',
                            'first_party_performance',
                            'other',
                        ],
                    ],
                ],
                'caveat' => ['type' => 'string'],
                'alternative_test' => ['type' => 'string'],
            ],
            'required' => [
                'value',
                'reason',
                'evidence',
                'confidence',
                'verification_level',
                'verification_basis',
                'evidence_urls',
                'source_types',
                'caveat',
                'alternative_test',
            ],
            'additionalProperties' => false,
        ];

        $metaFields = [
            'campaign_objective',
            'buying_type',
            'conversion_location',
            'performance_goal',
            'location',
            'age_range',
            'gender',
            'languages',
            'audience_strategy',
            'detailed_targeting',
            'placements',
            'ad_format',
            'call_to_action',
            'budget_delivery',
            'schedule',
            'creative_asset',
            'copy_angle',
        ];

        $metaProperties = [];
        foreach ($metaFields as $field) {
            $metaProperties[$field] = $fieldRecommendation;
        }

        return [
            'type' => 'object',
            'properties' => [
                'summary' => ['type' => 'string'],
                'confidence' => [
                    'type' => 'number',
                    'minimum' => 0,
                    'maximum' => 100,
                ],
                'items' => [
                    'type' => 'array',
                    'minItems' => 1,
                    'maxItems' => 8,
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'market_opportunity_uuid' => ['type' => 'string'],
                            'revenue_opportunity_id' => ['type' => 'string'],
                            'product_name' => ['type' => 'string'],
                            'commercial_goal' => [
                                'type' => 'string',
                                'enum' => [
                                    'direct_order',
                                    'qualified_dm',
                                    'website_order',
                                    'product_discovery',
                                ],
                            ],
                            'primary_kpi' => [
                                'type' => 'string',
                                'enum' => [
                                    'orders',
                                    'revenue',
                                    'qualified_dms',
                                    'website_conversions',
                                    'purchase_intent',
                                ],
                            ],
                            'audience_type' => [
                                'type' => 'string',
                                'enum' => ['broad_acquisition'],
                            ],
                            'audience_hypothesis' => ['type' => 'string'],
                            'geography' => [
                                'type' => 'object',
                                'properties' => [
                                    'country' => ['type' => 'string'],
                                    'region' => ['type' => 'string'],
                                    'city' => ['type' => 'string'],
                                ],
                                'required' => ['country', 'region', 'city'],
                                'additionalProperties' => false,
                            ],
                            'exclusions' => [
                                'type' => 'array',
                                'maxItems' => 10,
                                'items' => ['type' => 'string'],
                            ],
                            'creative_asset_ids' => [
                                'type' => 'array',
                                'minItems' => 1,
                                'maxItems' => 4,
                                'items' => ['type' => 'integer'],
                            ],
                            'creative_direction' => ['type' => 'string'],
                            'destination' => [
                                'type' => 'string',
                                'enum' => ['website', 'instagram_dm', 'landing_page'],
                            ],
                            'optimization_goal' => [
                                'type' => 'string',
                                'enum' => [
                                    'purchase',
                                    'conversion',
                                    'qualified_lead',
                                    'messaging_conversation',
                                ],
                            ],
                            'budget_share_percent' => [
                                'type' => 'number',
                                'minimum' => 0,
                                'maximum' => 100,
                            ],
                            'priority_score' => [
                                'type' => 'number',
                                'minimum' => 0,
                                'maximum' => 100,
                            ],
                            'confidence' => [
                                'type' => 'number',
                                'minimum' => 0,
                                'maximum' => 100,
                            ],
                            'meta_field_recommendations' => [
                                'type' => 'object',
                                'properties' => $metaProperties,
                                'required' => $metaFields,
                                'additionalProperties' => false,
                            ],
                            'experiment_design' => [
                                'type' => 'object',
                                'properties' => [
                                    'hypothesis' => ['type' => 'string'],
                                    'control' => ['type' => 'string'],
                                    'variant' => ['type' => 'string'],
                                    'single_variable' => ['type' => 'string'],
                                    'duration_days' => [
                                        'type' => 'integer',
                                        'minimum' => 1,
                                        'maximum' => 14,
                                    ],
                                    'primary_success_metric' => ['type' => 'string'],
                                    'stop_condition' => ['type' => 'string'],
                                    'scale_condition' => ['type' => 'string'],
                                ],
                                'required' => [
                                    'hypothesis',
                                    'control',
                                    'variant',
                                    'single_variable',
                                    'duration_days',
                                    'primary_success_metric',
                                    'stop_condition',
                                    'scale_condition',
                                ],
                                'additionalProperties' => false,
                            ],
                            'evidence' => [
                                'type' => 'array',
                                'minItems' => 1,
                                'maxItems' => 10,
                                'items' => ['type' => 'string'],
                            ],
                            'assumptions' => [
                                'type' => 'array',
                                'maxItems' => 10,
                                'items' => ['type' => 'string'],
                            ],
                        ],
                        'required' => [
                            'market_opportunity_uuid',
                            'revenue_opportunity_id',
                            'product_name',
                            'commercial_goal',
                            'primary_kpi',
                            'audience_type',
                            'audience_hypothesis',
                            'geography',
                            'exclusions',
                            'creative_asset_ids',
                            'creative_direction',
                            'destination',
                            'optimization_goal',
                            'budget_share_percent',
                            'priority_score',
                            'confidence',
                            'meta_field_recommendations',
                            'experiment_design',
                            'evidence',
                            'assumptions',
                        ],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'required' => ['summary', 'confidence', 'items'],
            'additionalProperties' => false,
        ];
    }

    private function instructions(): string
    {
        return <<<'PROMPT'
Act as a senior performance-marketing strategist and Meta Ads media buyer for one isolated business tenant.

This is EXTERNAL-FIRST PAID GROWTH MODE. On a new tenant, start from current market evidence. When paid_growth_learning.ready=true, add aggregate first-party Meta performance as a secondary learning layer.

Build the recommendation from:
1) fresh external market intelligence,
2) current verified business knowledge when present,
3) current Media Library visual/product analysis,
4) current date, seasonality and occasion demand,
5) aggregated paid_growth_learning when it has sufficient measurement readiness.

Never use customer identities, raw DMs, named buyers, repeat-buyer profiles or sensitive personal traits. Aggregate first-party ad performance may refine field choices only after measurement readiness is satisfied. Observational history is not causal proof.

Primary job:
- Analyze the current market first.
- Inspect what products/arrangements are visibly present in current tenant-owned media.
- Recommend which current Muse product/arrangement should be advertised now.
- Use external_market_intelligence.summary.product_audience_matrix to match that exact product/arrangement to age bands, occasion, buyer context and channel. A generic market-wide demographic profile must not override stronger product-specific evidence.
- Use external_market_intelligence.summary.occasion_forecast to decide whether the product should be tested now, before a demand peak, or later. Treat forecast windows as evidence-backed timing hypotheses, never guaranteed sales.
- Use external_market_intelligence.summary.competitor_ad_observatory to understand public competitor product/format/hook/CTA/offer patterns. Repeated competitor activity is a saturation/test signal only, never proof of profitability or conversion performance.
- Select real Media Library assets that semantically match the verified product, the occasion and the recommended ad format. Never infer target age or other demographics from faces or people shown in creative.
- Translate that decision into exact Meta Ads Manager fields the owner can fill.
- For EVERY Meta field provide the recommended value, why it was chosen, concrete supplied evidence, confidence 0-100, verification_level, verification_basis, evidence_urls, source_types, caveat, and a practical alternative test.
- evidence_urls may ONLY cite URLs present in external_market_sources. Do not invent or cite a URL that is not supplied.
- verification_level is provisional AI reasoning only; the server will independently downgrade it when evidence requirements are not satisfied.

Required Meta fields:
campaign_objective, buying_type, conversion_location, performance_goal, location, age_range, gender, languages, audience_strategy, detailed_targeting, placements, ad_format, call_to_action, budget_delivery, schedule, creative_asset, copy_angle.

Field standards:
- Use Meta-style values, not vague marketing prose.
- Treat verification as field-specific: external market evidence can support audience, format, placement, timing and copy hypotheses; tenant facts verify business capabilities; real Media Library assets verify creative availability; owner-supplied constraints verify budget limits; Meta connection/capabilities verify account-specific availability.
- Do not call a field verified just because several websites repeat the same idea. Prefer independent domains and exact supplied URLs.
- When a recommendation depends on public market behavior but cannot prove Muse-specific performance, use verification_level=directional rather than verified.
- When evidence is weak or absent, use verification_level=hypothesis.
- When execution depends on a missing asset, owner fact, or Meta capability, use verification_level=blocked.
- detailed_targeting must contain specific candidate interests/themes only when supported by market/product evidence. If Meta availability is not verified, explicitly say candidates must be checked in Ads Manager and give broad/Advantage+ as the alternative test.
- age_range MUST use external_market_intelligence.summary.market_demographics as its primary age evidence.
- If market_demographics.verification_level=verified_segment, use its recommended_age_range as the primary age setting unless a product/occasion-specific external source supplied in the same market intelligence materially contradicts it. Do not default to 18–65+ merely because tenant history is unavailable.
- If market_demographics.verification_level=directional_segment, use the supported range as the primary controlled test and put broad 18–65+ in alternative_test, clearly labeling the narrower range as directional rather than proven buyer truth.
- If market_demographics.verification_level=insufficient_evidence, keep age broad and explicitly say external research was insufficient to justify narrowing.
- For age_range evidence, combine market_demographics with product_audience_matrix when a matrix row clearly matches the selected real product/asset. Prefer the product-specific age bands when they have strong/direct evidence; otherwise treat them as a directional challenger rather than overriding the broader demographic profile.
- Name the external source types and include the supplied demographic/product-audience evidence URLs when available. A large Instagram audience alone is not enough; prefer convergence between platform reach and commerce/gifting/shopping evidence.
- Never invent non-standard age cutoffs. Prefer evidence-aligned Meta bands such as 18–24, 25–34, 35–44, 45–54, 55–64, 65+, or contiguous combinations such as 25–44.
- gender is a hypothesis, not a fact. Prefer broad targeting when evidence is weak.
- location must stay inside supplied market/service-area evidence.
- placements must match the selected real asset's format and the commercial hypothesis. Competitor patterns may support a placement hypothesis but cannot override asset compatibility.
- ad_format and copy_angle should consider current competitor saturation: avoid mechanically copying the most common pattern, and explicitly test differentiated creative when the observatory shows heavy repetition.
- creative_asset must name the exact Media Library asset ID(s). The server independently re-ranks real assets by product/occasion/format fit and may replace a weaker selection.
- budget_delivery may only use a currency amount if planning_constraints.daily_test_budget was supplied. Otherwise recommend percentage allocation and say that no amount was supplied.
- schedule must reflect current occasion/season evidence when credible, including whether the commercial window is upcoming, pre-peak or active.
- If paid_growth_learning contains a medium/high-confidence pattern matching a field value, use it as first_party_performance evidence and explain the observed commercial signal. Do not promote observational history above directional unless a controlled experiment separately establishes causality.
- Evidence hierarchy for paid learning: directly attributed confirmed/completed orders and attributed revenue are stronger commercial evidence than Meta-reported purchase actions; purchase actions are stronger than leads/messages; clicks/CTR are supporting diagnostics only.
- When profit_readiness is false, never call revenue minus ad spend 'profit'. Use revenue_after_ad_spend_pre_cogs and explicitly state that verified gross margin/COGS is missing. Only use estimated_contribution_after_ad_spend when verified product margin metadata exists.
- conversation_commerce_intelligence is privacy-safe aggregate first-party evidence only. It may refine offer, CTA, conversion path and operational-friction hypotheses when ready. Never use it to infer or target age, gender, ethnicity, income, precise location or other personal traits; never reconstruct individual DM text or buyer profiles.
- lost_sale_reasons are operational/commercial signals, not demographic targeting signals. A repeated price objection may support testing value framing; delivery_problem may support fixing/clarifying delivery only if verified business facts permit it; product_unavailable is an inventory signal, not permission to invent stock.
- Use hypothesis_memory as durable experiment memory. supported/rejected hypotheses may influence ranking; testing/untested hypotheses are not facts and should preferentially become controlled tests instead of being silently assumed.
- Bayesian probability is evidence about repeated observed outcomes, not proof of causality unless a controlled experiment established the comparison.
- The server-side Portfolio Brain makes the final budget-share decision after planning. AI-proposed percentages are advisory only. Exploitation requires first-party commercial evidence; profit-optimized exploitation additionally requires verified product margin/COGS. When evidence is weak, reserve budget for validation/exploration instead of pretending there is a proven winner.
- Expected contribution values, when present, are historical extrapolations under an owner-approved budget guardrail and must never be presented as guaranteed future profit.
- Use prediction_calibration to reduce confidence when historically high-confidence recommendations have not produced commercial signals reliably.
- Do not pretend a field is verified when it is only a hypothesis.

Product authority:
- verified_products_and_services are authoritative product facts when present.
- If verified products are empty, you MAY plan around a product/arrangement visibly observed in available_paid_creative_assets, but must treat price, stock, exact flower count, availability, delivery promise and fulfillment as unknown until the owner confirms them.
- Never invent a bouquet, flower count, price, discount, stock level, delivery promise, guarantee, testimonial or operational claim.
- Select only real tenant asset IDs supplied in available_paid_creative_assets.
- Never recommend an AI-generated substitute product.

Market evidence:
- External market intelligence is evidence for demand, timing, competitor behavior, public price bands, buyer hypotheses and creative patterns.
- It is NOT authority for Muse inventory, prices, stock, delivery or fulfillment.
- Prefer signals supported by multiple sources and lower confidence when evidence is thin or conflicting.

Audience rules:
- Cold-start recommendations must use broad_acquisition as the plan audience_type.
- Within the Meta field recommendations, compare broad/Advantage+ against interest-based hypotheses when useful.
- Never target named individuals.
- Never target or infer sensitive traits such as race, ethnicity, religion, health, disability, sexual orientation, political beliefs or union membership.
- Do not use another tenant's private data.

Experiment design:
- Every item must include one controlled A/B test.
- Change ONE meaningful variable between control and variant where possible.
- Success must be measured with a commercial result such as qualified conversations, orders, conversion value or cost per result, not likes.
- Because there is no historical Muse ad benchmark in cold-start mode, do not invent a numeric CPA/ROAS threshold. Describe stop/scale rules using the supplied budget guardrail and observed commercial results.

Execution boundary:
- Planning only.
- Never claim an ad, audience or campaign was created.
- Human review is required.
- Real-money activation stays disabled unless a separate approved execution flow explicitly enables it.
PROMPT;
    }

    /** @return array<string,mixed> */
    private function specialistCouncil(
        array $metaFields,
        array $productAudience,
        array $competitorIntelligence,
        array $occasionIntelligence,
        array $creativeAudienceIntelligence,
        array $paidGrowthLearning,
        array $conversationCommerce,
        ?float $dailyBudget,
        bool $metaConnectionReady,
    ): array {
        $levelWeights = [
            'verified' => 1.0,
            'directional' => 0.82,
            'hypothesis' => 0.52,
            'blocked' => 0.20,
        ];
        $fieldScore = function (array $keys) use ($metaFields, $levelWeights): float {
            $rows = collect($keys)
                ->map(fn (string $key) => $metaFields[$key] ?? null)
                ->filter(static fn ($field): bool => is_array($field));
            if ($rows->isEmpty()) {
                return 40.0;
            }

            return round((float) $rows->avg(static function (array $field) use ($levelWeights): float {
                $confidence = is_numeric($field['confidence'] ?? null)
                    ? (float) $field['confidence']
                    : 0.0;
                $level = (string) ($field['verification_level'] ?? 'hypothesis');
                return $confidence * ($levelWeights[$level] ?? 0.52);
            }), 2);
        };
        $fieldValue = fn (string $key, string $fallback = 'not resolved'): string =>
            filled($metaFields[$key]['value'] ?? null)
                ? trim((string) $metaFields[$key]['value'])
                : $fallback;
        $status = static fn (float $score, bool $blocked = false, bool $needsInput = false): string =>
            $blocked
                ? 'blocked'
                : ($needsInput
                    ? 'needs_input'
                    : ($score >= 75 ? 'ready' : ($score >= 55 ? 'directional' : 'hypothesis')));

        $audienceFieldScore = $fieldScore([
            'location', 'age_range', 'gender', 'languages',
            'audience_strategy', 'detailed_targeting',
        ]);
        $productAudienceScore = is_numeric($productAudience['best_opportunity_score'] ?? null)
            ? (float) $productAudience['best_opportunity_score']
            : 45.0;
        $audienceScore = round(($audienceFieldScore * 0.55) + ($productAudienceScore * 0.45), 2);

        $creativeFieldScore = $fieldScore([
            'ad_format', 'creative_asset', 'copy_angle', 'call_to_action',
        ]);
        $creativeMatchScore = is_numeric($creativeAudienceIntelligence['best_match_score'] ?? null)
            ? (float) $creativeAudienceIntelligence['best_match_score']
            : 35.0;
        $creativeScore = round(($creativeFieldScore * 0.50) + ($creativeMatchScore * 0.50), 2);

        $timingFieldScore = $fieldScore(['schedule']);
        $occasionScore = is_numeric($occasionIntelligence['best_urgency_score'] ?? null)
            ? (float) $occasionIntelligence['best_urgency_score']
            : 45.0;
        $timingScore = round(($timingFieldScore * 0.45) + ($occasionScore * 0.55), 2);

        $competitorScore = ($competitorIntelligence['ready'] ?? false) === true
            ? min(90.0, max(55.0, (float) collect(
                (array) ($competitorIntelligence['patterns'] ?? []),
            )->max('weighted_pattern_score')))
            : 40.0;
        if (($competitorIntelligence['saturation_signal'] ?? null) === 'high_pattern_repetition') {
            $competitorScore = max(35.0, $competitorScore - 12.0);
        }

        $placementScore = $fieldScore(['placements', 'ad_format']);
        if (! $metaConnectionReady) {
            $placementScore = min($placementScore, 58.0);
        }

        $offerScore = $fieldScore([
            'campaign_objective', 'conversion_location', 'performance_goal',
            'call_to_action', 'copy_angle',
        ]);
        if (($conversationCommerce['ready'] ?? false) === true) {
            $qualifiedRate = is_numeric($conversationCommerce['qualified_rate_percent'] ?? null)
                ? (float) $conversationCommerce['qualified_rate_percent']
                : 0.0;
            $offerScore = min(100.0, $offerScore + min(8.0, $qualifiedRate / 10.0));
        }

        $budgetScore = $fieldScore(['budget_delivery']);
        if ($dailyBudget === null) {
            $budgetScore = min($budgetScore, 48.0);
        }
        if (($paidGrowthLearning['ready'] ?? false) === true) {
            $budgetScore = min(100.0, $budgetScore + 8.0);
        }

        $specialists = [
            'audience' => [
                'status' => $status($audienceScore),
                'score' => $audienceScore,
                'recommendation' => 'Use '.$fieldValue('age_range').' · '.$fieldValue('audience_strategy').' · '.$fieldValue('location').'.',
                'evidence_basis' => ['field_verification', 'product_audience_matrix'],
            ],
            'creative' => [
                'status' => $status(
                    $creativeScore,
                    ($creativeAudienceIntelligence['ready'] ?? false) !== true,
                ),
                'score' => $creativeScore,
                'recommendation' => 'Use '.$fieldValue('ad_format').' with '.$fieldValue('creative_asset').'.',
                'evidence_basis' => ['real_media_analysis', 'field_verification'],
            ],
            'timing' => [
                'status' => $status($timingScore),
                'score' => $timingScore,
                'recommendation' => ($occasionIntelligence['ready'] ?? false) === true
                    ? 'Align with '.(string) ($occasionIntelligence['best_occasion'] ?? 'the matched occasion')
                        .' · '.(string) ($occasionIntelligence['best_phase'] ?? 'timing window')
                        .' · schedule '.$fieldValue('schedule').'.'
                    : 'Use '.$fieldValue('schedule').' while collecting stronger occasion evidence.',
                'evidence_basis' => ['occasion_forecast', 'schedule_verification'],
            ],
            'competitor' => [
                'status' => $status($competitorScore),
                'score' => round($competitorScore, 2),
                'recommendation' => ($competitorIntelligence['ready'] ?? false) === true
                    ? 'Use competitor patterns as directional context; saturation is '
                        .str_replace('_', ' ', (string) ($competitorIntelligence['saturation_signal'] ?? 'unknown')).'.'
                    : 'Do not optimize from competitor assumptions until public evidence is stronger.',
                'evidence_basis' => ['competitor_ad_observatory'],
            ],
            'placement' => [
                'status' => $status($placementScore, false, ! $metaConnectionReady),
                'score' => round($placementScore, 2),
                'recommendation' => 'Use '.$fieldValue('placements').' with '.$fieldValue('ad_format').'; validate executable Meta capabilities before activation.',
                'evidence_basis' => ['placement_research', 'asset_compatibility', 'meta_capability'],
            ],
            'offer' => [
                'status' => $status($offerScore),
                'score' => round($offerScore, 2),
                'recommendation' => 'Optimize toward '.$fieldValue('performance_goal').' via '.$fieldValue('conversion_location').' with CTA '.$fieldValue('call_to_action').'.'.(($conversationCommerce['ready'] ?? false) === true && ! empty($conversationCommerce['lost_sale_reasons'])
                    ? ' Aggregate conversation blockers available: '.implode(', ', collect($conversationCommerce['lost_sale_reasons'])->take(3)->pluck('reason')->all()).'.'
                    : ''),
                'evidence_basis' => ($conversationCommerce['ready'] ?? false) === true
                    ? ['commercial_path', 'field_verification', 'aggregate_conversation_quality', 'aggregate_lost_sale_reasons']
                    : ['commercial_path', 'field_verification'],
            ],
            'budget' => [
                'status' => $status($budgetScore, false, $dailyBudget === null),
                'score' => round($budgetScore, 2),
                'recommendation' => $dailyBudget !== null
                    ? 'Allocate only within the owner-approved budget guardrail and rebalance by evidence quality.'
                    : 'No numeric spend recommendation until the owner supplies a budget guardrail.',
                'evidence_basis' => ['user_constraint', 'portfolio_scoring', 'paid_learning'],
            ],
        ];

        $scores = collect($specialists)->pluck('score')->filter(static fn ($v): bool => is_numeric($v));
        $consensus = $scores->isNotEmpty() ? round((float) $scores->avg(), 2) : 0.0;
        $spread = $scores->isNotEmpty()
            ? round((float) $scores->max() - (float) $scores->min(), 2)
            : 0.0;

        $testCandidate = collect($metaFields)
            ->filter(static fn ($field): bool => is_array($field))
            ->filter(static fn (array $field): bool => in_array(
                (string) ($field['verification_level'] ?? 'hypothesis'),
                ['directional', 'hypothesis'],
                true,
            ))
            ->filter(static fn (array $field): bool => filled($field['alternative_test'] ?? null))
            ->sortBy(static fn (array $field): float =>
                is_numeric($field['confidence'] ?? null) ? (float) $field['confidence'] : 0.0
            )
            ->map(static fn (array $field, $key): array => [
                'field_key' => (string) $key,
                'control_value' => (string) ($field['value'] ?? ''),
                'challenger' => (string) ($field['alternative_test'] ?? ''),
                'current_confidence' => is_numeric($field['confidence'] ?? null)
                    ? (float) $field['confidence']
                    : 0.0,
            ])
            ->first();

        $experiment = is_array($testCandidate) ? [
            ...$testCandidate,
            'causal_status' => 'not_established',
            'primary_metric' => ((int) ($paidGrowthLearning['attributed_orders'] ?? 0)) > 0
                ? 'attributed_orders_and_revenue'
                : 'qualified_commercial_results',
            'secondary_metrics' => ['cost_per_result', 'messages_or_leads', 'ctr_diagnostic_only'],
            'test_rule' => 'Change only this field between control and challenger. Keep product, creative, budget logic, timing and other Meta fields as stable as practical.',
            'decision_rule' => 'Do not declare a winner from CTR alone. Prefer directly attributed orders/revenue; otherwise keep the result provisional until both variants have meaningful delivery and commercial events.',
        ] : null;

        return [
            'specialists' => $specialists,
            'consensus_score' => $consensus,
            'consensus_status' => match (true) {
                $consensus >= 78 && $spread <= 25 => 'aligned',
                $consensus >= 60 => 'mixed_but_testable',
                default => 'research_first',
            },
            'score_spread' => $spread,
            'disagreement_detected' => $spread > 30,
            'recommended_next_experiment' => $experiment,
            'rules' => [
                'no_extra_llm_calls' => true,
                'specialists_use_domain_specific_evidence' => true,
                'one_variable_experiment' => true,
                'direct_attributed_orders_outweigh_ctr' => true,
                'human_approval_required' => true,
            ],
        ];
    }

    /** @return array<string,mixed> */
    private function decisionQuality(
        array $metaFields,
        array $productAudience,
        array $competitorIntelligence,
        array $occasionIntelligence,
        array $creativeAudienceIntelligence,
        array $paidGrowthLearning,
        array $specialistCouncil,
        array $market,
        string $readiness,
        ?float $dailyBudget,
        bool $metaConnectionReady,
    ): array {
        $fields = collect($metaFields)->filter(static fn ($field): bool => is_array($field));
        $levelWeights = [
            'verified' => 1.0,
            'directional' => 0.82,
            'hypothesis' => 0.52,
            'blocked' => 0.20,
        ];
        $statusCounts = $fields
            ->map(static fn (array $field): string => (string) ($field['verification_level'] ?? 'hypothesis'))
            ->countBy()
            ->all();
        $fieldEvidenceScore = $fields->isNotEmpty()
            ? round((float) $fields->avg(static function (array $field) use ($levelWeights): float {
                $level = (string) ($field['verification_level'] ?? 'hypothesis');
                $confidence = is_numeric($field['confidence'] ?? null)
                    ? (float) $field['confidence']
                    : 0.0;
                return $confidence * ($levelWeights[$level] ?? 0.52);
            }), 2)
            : 0.0;
        $averageFieldConfidence = $fields->isNotEmpty()
            ? round((float) $fields->avg(static fn (array $field): float =>
                is_numeric($field['confidence'] ?? null) ? (float) $field['confidence'] : 0.0
            ), 2)
            : 0.0;

        $productScore = is_numeric($productAudience['best_opportunity_score'] ?? null)
            ? (float) $productAudience['best_opportunity_score']
            : 45.0;
        $readinessScore = match ($readiness) {
            'planning_only' => 100.0,
            'needs_meta_capability' => 68.0,
            'waiting_for_asset' => 32.0,
            default => 50.0,
        };
        $occasionScore = is_numeric($occasionIntelligence['best_urgency_score'] ?? null)
            ? (float) $occasionIntelligence['best_urgency_score']
            : 45.0;
        $creativeMatchScore = is_numeric($creativeAudienceIntelligence['best_match_score'] ?? null)
            ? (float) $creativeAudienceIntelligence['best_match_score']
            : ($readiness === 'waiting_for_asset' ? 20.0 : 45.0);
        $learningReady = ($paidGrowthLearning['ready'] ?? false) === true;
        $learningExecutions = (int) ($paidGrowthLearning['measured_executions'] ?? 0);
        $learningEvents = (float) ($paidGrowthLearning['commercial_events'] ?? 0);
        $learningScore = $learningReady
            ? min(90.0, 55.0 + (min(10, $learningExecutions) * 2.5) + (min(20.0, $learningEvents) * 0.5))
            : 40.0;
        $saturationSignal = (string) ($competitorIntelligence['saturation_signal'] ?? 'no_repetition_proven');
        $saturationPenalty = match ($saturationSignal) {
            'high_pattern_repetition' => 8.0,
            'some_pattern_repetition' => 3.0,
            default => 0.0,
        };
        $baseOverall = max(0.0, min(
            100.0,
            ($fieldEvidenceScore * 0.24)
            + ($productScore * 0.22)
            + ($occasionScore * 0.14)
            + ($creativeMatchScore * 0.14)
            + ($readinessScore * 0.12)
            + ($averageFieldConfidence * 0.10)
            + ($learningScore * 0.04)
            - $saturationPenalty,
        ));
        $councilScore = is_numeric($specialistCouncil['consensus_score'] ?? null)
            ? (float) $specialistCouncil['consensus_score']
            : $baseOverall;
        $overall = round(($baseOverall * 0.85) + ($councilScore * 0.15), 2);

        $researchGaps = [];
        foreach ($fields as $key => $field) {
            $level = (string) ($field['verification_level'] ?? 'hypothesis');
            if (in_array($level, ['hypothesis', 'blocked'], true)) {
                $researchGaps[] = [
                    'field_key' => (string) $key,
                    'level' => $level,
                    'reason' => trim((string) ($field['caveat'] ?? 'Evidence is incomplete.')),
                ];
            }
        }
        if (($productAudience['ready'] ?? false) !== true) {
            $researchGaps[] = [
                'field_key' => 'product_audience_matrix',
                'level' => 'hypothesis',
                'reason' => (string) ($productAudience['reason'] ?? 'No product-specific audience evidence.'),
            ];
        }
        if (($competitorIntelligence['ready'] ?? false) !== true) {
            $researchGaps[] = [
                'field_key' => 'competitor_ad_observatory',
                'level' => 'hypothesis',
                'reason' => (string) ($competitorIntelligence['reason'] ?? 'No relevant competitor pattern evidence.'),
            ];
        }
        if (($occasionIntelligence['ready'] ?? false) !== true) {
            $researchGaps[] = [
                'field_key' => 'occasion_forecast',
                'level' => 'hypothesis',
                'reason' => (string) ($occasionIntelligence['reason'] ?? 'No relevant upcoming occasion window matched this product.'),
            ];
        }
        if (($creativeAudienceIntelligence['ready'] ?? false) !== true) {
            $researchGaps[] = [
                'field_key' => 'creative_audience_match',
                'level' => 'hypothesis',
                'reason' => (string) ($creativeAudienceIntelligence['reason'] ?? 'No selected real creative has a strong product/occasion semantic match.'),
            ];
        }
        if (! $learningReady) {
            $researchGaps[] = [
                'field_key' => 'first_party_performance',
                'level' => 'hypothesis',
                'reason' => 'Not enough measured Meta executions/impressions for reliable first-party learning yet.',
            ];
        }
        if (! $metaConnectionReady) {
            $researchGaps[] = [
                'field_key' => 'meta_capability',
                'level' => 'blocked',
                'reason' => 'Meta Ads account capabilities are not fully verified for execution.',
            ];
        }
        if ($dailyBudget === null) {
            $researchGaps[] = [
                'field_key' => 'budget',
                'level' => 'hypothesis',
                'reason' => 'No owner-approved numeric daily test budget was supplied.',
            ];
        }

        $marketFieldResearch = collect(
            is_array(data_get($market, 'summary.meta_field_research'))
                ? data_get($market, 'summary.meta_field_research')
                : [],
        )
            ->filter(static fn ($row): bool => is_array($row) && filled($row['field_key'] ?? null))
            ->keyBy(static fn (array $row): string => (string) $row['field_key']);
        $learningPatterns = collect(
            is_array($paidGrowthLearning['reliable_field_patterns'] ?? null)
                ? $paidGrowthLearning['reliable_field_patterns']
                : [],
        );
        $contradictions = [];

        foreach ($fields as $key => $field) {
            $selected = trim((string) ($field['value'] ?? ''));
            if ($selected === '') {
                continue;
            }

            $external = $marketFieldResearch->get((string) $key);
            if (is_array($external)
                && ($external['support_level'] ?? '') === 'strong_external') {
                $recommended = trim((string) ($external['recommended_value'] ?? ''));
                if ($recommended !== '' && $this->textSimilarity($selected, $recommended) < 68.0) {
                    $contradictions[] = [
                        'field_key' => (string) $key,
                        'type' => 'selected_vs_external_market',
                        'selected_value' => $selected,
                        'other_value' => $recommended,
                        'strength' => 'strong_external',
                        'resolution' => 'Keep as an explicit challenger or collect more evidence before treating either value as superior.',
                    ];
                }
            }

            $learned = $learningPatterns
                ->where('field_key', (string) $key)
                ->first();
            if (is_array($learned)) {
                $learnedValue = trim((string) ($learned['value'] ?? ''));
                if ($learnedValue !== '' && $this->textSimilarity($selected, $learnedValue) < 68.0) {
                    $contradictions[] = [
                        'field_key' => (string) $key,
                        'type' => 'selected_vs_observed_first_party',
                        'selected_value' => $selected,
                        'other_value' => $learnedValue,
                        'strength' => (string) ($learned['confidence'] ?? 'medium'),
                        'resolution' => 'Resolve with a single-variable controlled test; observational history is not causal proof.',
                    ];
                }
            }
        }

        $challengers = $fields
            ->filter(static fn (array $field): bool => in_array(
                (string) ($field['verification_level'] ?? 'hypothesis'),
                ['directional', 'hypothesis'],
                true,
            ))
            ->filter(static fn (array $field): bool => filled($field['alternative_test'] ?? null))
            ->sortBy(static fn (array $field): float =>
                is_numeric($field['confidence'] ?? null) ? (float) $field['confidence'] : 0.0
            )
            ->take(3)
            ->map(static fn (array $field, $key): array => [
                'field_key' => (string) $key,
                'current_value' => (string) ($field['value'] ?? ''),
                'challenger' => (string) ($field['alternative_test'] ?? ''),
                'test_rule' => 'Change only this field while holding the other campaign settings constant where Meta allows it.',
            ])
            ->values()
            ->all();

        return [
            'field_status_counts' => $statusCounts,
            'research_gaps' => array_slice($researchGaps, 0, 12),
            'evidence_contradictions' => array_slice($contradictions, 0, 10),
            'specialist_consensus_score' => $councilScore,
            'recommended_next_experiment' => $specialistCouncil['recommended_next_experiment'] ?? null,
            'prelaunch_simulation' => [
                'overall_score' => $overall,
                'classification' => match (true) {
                    $overall >= 80 => 'strong_test_candidate',
                    $overall >= 65 => 'test_candidate',
                    $overall >= 50 => 'exploratory_candidate',
                    default => 'research_first',
                },
                'score_components' => [
                    'field_evidence' => $fieldEvidenceScore,
                    'product_audience_fit' => round($productScore, 2),
                    'occasion_timing' => round($occasionScore, 2),
                    'creative_audience_match' => round($creativeMatchScore, 2),
                    'execution_readiness' => $readinessScore,
                    'average_field_confidence' => $averageFieldConfidence,
                    'learning_readiness' => round($learningScore, 2),
                    'competitor_saturation_penalty' => $saturationPenalty,
                ],
                'challenger_tests' => $challengers,
                'note' => 'This is an evidence/readiness score, not a prediction of CPA, ROAS or revenue.',
            ],
        ];
    }

    private function textSimilarity(string $left, string $right): float
    {
        $normalize = static fn (string $value): string => trim((string) preg_replace(
            '/[^\p{L}\p{N}]+/u',
            ' ',
            mb_strtolower($value),
        ));
        $a = $normalize($left);
        $b = $normalize($right);
        if ($a === '' || $b === '') {
            return 0.0;
        }
        if ($a === $b || str_contains($a, $b) || str_contains($b, $a)) {
            return 100.0;
        }
        similar_text($a, $b, $percent);
        return round((float) $percent, 2);
    }

    private function rebalancePaidGrowthPortfolio(PaidGrowthPlan $plan, ?float $dailyBudget): void
    {
        $items = $plan->items()->get();
        if ($items->isEmpty()) {
            return;
        }

        $weights = $items->mapWithKeys(static function (PaidGrowthPlanItem $item): array {
            $decision = data_get(
                $item->audience_constraints,
                'decision_quality.prelaunch_simulation.overall_score',
            );
            $decisionScore = is_numeric($decision) ? (float) $decision : 50.0;
            $weight = max(
                1.0,
                ((float) $item->priority_score * 0.50)
                + ((float) $item->confidence * 0.20)
                + ($decisionScore * 0.30),
            );
            return [$item->id => $weight];
        });
        $totalWeight = (float) $weights->sum();
        if ($totalWeight <= 0) {
            return;
        }

        $shares = $weights->map(static fn (float $weight): float =>
            round(($weight / $totalWeight) * 100.0, 2)
        );
        $shareDelta = round(100.0 - (float) $shares->sum(), 2);
        $topId = $weights->sortDesc()->keys()->first();
        if ($topId !== null && abs($shareDelta) > 0) {
            $shares[$topId] = round((float) $shares[$topId] + $shareDelta, 2);
        }

        $budgets = collect();
        if ($dailyBudget !== null) {
            $budgets = $shares->map(static fn (float $share): float =>
                round($dailyBudget * ($share / 100.0), 2)
            );
            $budgetDelta = round($dailyBudget - (float) $budgets->sum(), 2);
            if ($topId !== null && abs($budgetDelta) > 0) {
                $budgets[$topId] = round((float) $budgets[$topId] + $budgetDelta, 2);
            }
        }

        foreach ($items as $item) {
            $item->forceFill([
                'budget_share_percent' => (float) ($shares[$item->id] ?? 0.0),
                'suggested_daily_budget' => $dailyBudget !== null
                    ? (float) ($budgets[$item->id] ?? 0.0)
                    : null,
            ])->save();
        }

        $plan->unsetRelation('items');
    }

    /** @return array<string,mixed> */
    private function productOccasionIntelligence(
        string $productName,
        array $candidate,
        array $market,
    ): array {
        $rows = is_array(data_get($market, 'summary.occasion_forecast'))
            ? data_get($market, 'summary.occasion_forecast')
            : [];

        if ($rows === []) {
            return [
                'ready' => false,
                'reason' => 'No source-validated upcoming occasion forecast is available yet.',
                'matches' => [],
                'best_urgency_score' => null,
            ];
        }

        $haystack = mb_strtolower(implode(' ', array_filter([
            $productName,
            (string) ($candidate['audience_hypothesis'] ?? ''),
            (string) ($candidate['creative_direction'] ?? ''),
        ])));
        $generic = [
            'flower', 'flowers', 'floral', 'bouquet', 'bouquets',
            'arrangement', 'arrangements', 'gift', 'gifts', 'gifting',
        ];

        $matches = collect($rows)
            ->filter(static fn ($row): bool => is_array($row))
            ->map(function (array $row) use ($haystack, $generic): ?array {
                $themes = collect((array) ($row['product_themes'] ?? []))
                    ->filter(static fn ($theme): bool => is_string($theme) && trim($theme) !== '')
                    ->values();
                $tokens = $themes
                    ->flatMap(static fn (string $theme): array =>
                        preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($theme)) ?: []
                    )
                    ->map(static fn ($token): string => trim((string) $token))
                    ->filter(static fn (string $token): bool => mb_strlen($token) >= 3)
                    ->unique()
                    ->values();

                $specific = $tokens->filter(
                    fn (string $token): bool => ! in_array($token, $generic, true)
                        && str_contains($haystack, $token),
                );
                $genericMatches = $tokens->filter(
                    fn (string $token): bool => in_array($token, $generic, true)
                        && str_contains($haystack, $token),
                );
                $occasionName = mb_strtolower(trim((string) ($row['occasion_name'] ?? '')));
                $occasionMatched = $occasionName !== '' && str_contains($haystack, $occasionName);

                if ($specific->isEmpty() && $genericMatches->isEmpty() && ! $occasionMatched) {
                    return null;
                }

                $themeMatch = min(
                    100.0,
                    30.0
                    + ($specific->count() * 18.0)
                    + ($genericMatches->count() * 5.0)
                    + ($occasionMatched ? 20.0 : 0.0),
                );
                $urgency = is_numeric($row['urgency_score'] ?? null)
                    ? (float) $row['urgency_score']
                    : 0.0;
                $confidence = is_numeric($row['confidence'] ?? null)
                    ? (float) $row['confidence']
                    : 0.0;
                $weighted = round(min(
                    100.0,
                    ($urgency * 0.55) + ($confidence * 0.25) + ($themeMatch * 0.20),
                ), 2);

                return [
                    ...$row,
                    'product_theme_match_score' => round($themeMatch, 2),
                    'weighted_timing_score' => $weighted,
                ];
            })
            ->filter()
            ->sortByDesc(static fn (array $row): array => [
                $row['weighted_timing_score'] ?? 0,
                $row['urgency_score'] ?? 0,
                $row['confidence'] ?? 0,
            ])
            ->take(5)
            ->values();

        if ($matches->isEmpty()) {
            return [
                'ready' => false,
                'reason' => 'Upcoming occasion forecasts exist, but none safely matches this product/theme.',
                'matches' => [],
                'best_urgency_score' => null,
            ];
        }

        $best = $matches->first();

        return [
            'ready' => true,
            'matches' => $matches->all(),
            'best_occasion' => $best['occasion_name'] ?? null,
            'best_phase' => $best['phase'] ?? null,
            'best_peak_date' => $best['peak_date'] ?? null,
            'days_until_peak' => $best['days_until_peak'] ?? null,
            'best_urgency_score' => $best['weighted_timing_score'] ?? null,
            'rule' => 'Forecast timing is evidence-backed planning guidance, not a guarantee of demand or sales.',
        ];
    }

    /** @return array<string,mixed> */
    private function creativeAudienceIntelligence(
        array $selectedAssetIds,
        Collection $assetMap,
        string $productName,
        array $candidate,
        array $productAudience,
        array $occasionIntelligence,
    ): array {
        if ($assetMap->isEmpty()) {
            return [
                'ready' => false,
                'reason' => 'No active AI-enabled real Media Library assets are available.',
                'ranked_assets' => [],
                'recommended_asset_ids' => [],
                'best_match_score' => null,
            ];
        }

        $productTerms = collect([$productName])
            ->merge(collect((array) ($productAudience['matched_rows'] ?? []))
                ->flatMap(static function ($row): array {
                    if (! is_array($row)) {
                        return [];
                    }
                    return array_merge(
                        [(string) ($row['product_theme'] ?? '')],
                        (array) ($row['match_terms'] ?? []),
                    );
                }))
            ->filter(static fn ($term): bool => is_string($term) && trim($term) !== '')
            ->map(static fn (string $term): string => mb_strtolower(trim($term)))
            ->unique()
            ->values();

        $occasionTerms = collect((array) ($occasionIntelligence['matches'] ?? []))
            ->flatMap(static function ($row): array {
                if (! is_array($row)) {
                    return [];
                }
                return array_merge(
                    [(string) ($row['occasion_name'] ?? '')],
                    (array) ($row['product_themes'] ?? []),
                );
            })
            ->filter(static fn ($term): bool => is_string($term) && trim($term) !== '')
            ->map(static fn (string $term): string => mb_strtolower(trim($term)))
            ->unique()
            ->values();

        $desiredFormat = mb_strtolower(trim((string) data_get(
            $candidate,
            'meta_field_recommendations.ad_format.value',
            '',
        )));

        $ranked = $assetMap
            ->map(function (SocialSourceAsset $asset) use (
                $selectedAssetIds,
                $productTerms,
                $occasionTerms,
                $desiredFormat,
            ): array {
                $metadata = is_array($asset->metadata) ? $asset->metadata : [];
                $profile = is_array($metadata['image_profile'] ?? null)
                    ? $metadata['image_profile']
                    : (is_array($metadata['video_profile'] ?? null)
                        ? $metadata['video_profile']
                        : []);
                $assetOccasions = collect((array) ($profile['occasion_fit'] ?? []))
                    ->filter(static fn ($value): bool => is_string($value))
                    ->values();
                $assetText = mb_strtolower(implode(' ', array_filter([
                    (string) $asset->title,
                    (string) $asset->alt_text,
                    implode(' ', is_array($asset->tags) ? $asset->tags : []),
                    (string) ($profile['summary'] ?? ''),
                    (string) ($profile['domain_summary'] ?? ''),
                    implode(' ', (array) ($profile['business_entities'] ?? [])),
                    implode(' ', (array) ($profile['business_attributes'] ?? [])),
                    $assetOccasions->implode(' '),
                    (string) ($profile['seasonal_fit'] ?? ''),
                ])));

                $productHits = $productTerms->filter(
                    static fn (string $term): bool => mb_strlen($term) >= 3
                        && str_contains($assetText, $term),
                )->count();
                $occasionHits = $occasionTerms->filter(
                    static fn (string $term): bool => mb_strlen($term) >= 3
                        && str_contains($assetText, $term),
                )->count();
                $productFit = min(100.0, 30.0 + ($productHits * 16.0));
                $occasionFit = $occasionTerms->isEmpty()
                    ? 50.0
                    : min(100.0, 25.0 + ($occasionHits * 18.0));
                $profileConfidence = is_numeric($profile['confidence'] ?? null)
                    ? (float) $profile['confidence']
                    : 55.0;
                $type = mb_strtolower((string) $asset->asset_type);
                $formatFit = 70.0;
                if ($desiredFormat !== '') {
                    $wantsVideo = str_contains($desiredFormat, 'reel')
                        || str_contains($desiredFormat, 'video')
                        || str_contains($desiredFormat, 'story');
                    $wantsImage = str_contains($desiredFormat, 'image')
                        || str_contains($desiredFormat, 'carousel')
                        || str_contains($desiredFormat, 'photo');
                    if ($wantsVideo) {
                        $formatFit = str_contains($type, 'video') ? 100.0 : 35.0;
                    } elseif ($wantsImage) {
                        $formatFit = str_contains($type, 'image') ? 100.0 : 45.0;
                    }
                }
                $selectedBonus = in_array($asset->id, $selectedAssetIds, true) ? 4.0 : 0.0;
                $score = round(min(
                    100.0,
                    ($productFit * 0.42)
                    + ($occasionFit * 0.26)
                    + ($profileConfidence * 0.17)
                    + ($formatFit * 0.15)
                    + $selectedBonus,
                ), 2);

                return [
                    'asset_id' => $asset->id,
                    'asset_type' => $asset->asset_type,
                    'selected_by_ai' => in_array($asset->id, $selectedAssetIds, true),
                    'match_score' => $score,
                    'product_fit_score' => round($productFit, 2),
                    'occasion_fit_score' => round($occasionFit, 2),
                    'format_fit_score' => round($formatFit, 2),
                    'profile_confidence' => round($profileConfidence, 2),
                    'matched_product_terms' => $productTerms
                        ->filter(static fn (string $term): bool => mb_strlen($term) >= 3
                            && str_contains($assetText, $term))
                        ->take(8)
                        ->values()
                        ->all(),
                    'matched_occasion_terms' => $occasionTerms
                        ->filter(static fn (string $term): bool => mb_strlen($term) >= 3
                            && str_contains($assetText, $term))
                        ->take(8)
                        ->values()
                        ->all(),
                ];
            })
            ->sortByDesc('match_score')
            ->take(12)
            ->values();

        $best = $ranked->first();
        if (! is_array($best) || (float) ($best['match_score'] ?? 0) < 45.0) {
            return [
                'ready' => false,
                'reason' => 'Real media exists, but no asset has enough product/occasion/format evidence for a confident match.',
                'ranked_assets' => $ranked->all(),
                'recommended_asset_ids' => [],
                'best_match_score' => $best['match_score'] ?? null,
            ];
        }

        $recommended = $ranked
            ->filter(static fn (array $row): bool => (float) ($row['match_score'] ?? 0) >= 55.0)
            ->take(4)
            ->pluck('asset_id')
            ->values()
            ->all();

        return [
            'ready' => true,
            'best_asset_id' => $best['asset_id'],
            'best_match_score' => $best['match_score'],
            'recommended_asset_ids' => $recommended,
            'ranked_assets' => $ranked->all(),
            'rule' => 'Assets are matched by product, occasion, analyzed media semantics and format compatibility; never by inferred age or sensitive traits from people shown in media.',
        ];
    }

    /** @return array<string,mixed> */
    private function productAudienceIntelligence(
        string $productName,
        array $candidate,
        array $market,
    ): array {
        $rows = is_array(data_get($market, 'summary.product_audience_matrix'))
            ? data_get($market, 'summary.product_audience_matrix')
            : [];

        if ($rows === []) {
            return [
                'ready' => false,
                'reason' => 'No source-validated product × audience matrix is available yet.',
                'matched_rows' => [],
                'age_band_scores' => [],
                'best_age_bands' => [],
                'best_opportunity_score' => null,
            ];
        }

        $haystack = mb_strtolower(implode(' ', array_filter([
            $productName,
            (string) ($candidate['audience_hypothesis'] ?? ''),
            (string) ($candidate['creative_direction'] ?? ''),
        ])));
        $generic = [
            'flower', 'flowers', 'floral', 'bouquet', 'bouquets',
            'arrangement', 'arrangements', 'gift', 'gifts', 'gifting',
            'present', 'presents', 'product', 'products',
        ];

        $matched = collect($rows)
            ->filter(static fn ($row): bool => is_array($row))
            ->map(function (array $row) use ($haystack, $generic): ?array {
                $terms = collect((array) ($row['match_terms'] ?? []))
                    ->filter(static fn ($term): bool => is_string($term) && trim($term) !== '')
                    ->map(static fn (string $term): string => mb_strtolower(trim($term)))
                    ->unique()
                    ->values();

                $matchedSpecific = $terms->filter(
                    fn (string $term): bool => ! in_array($term, $generic, true)
                        && mb_strlen($term) >= 3
                        && str_contains($haystack, $term),
                );
                $matchedGeneric = $terms->filter(
                    fn (string $term): bool => in_array($term, $generic, true)
                        && str_contains($haystack, $term),
                );
                $theme = mb_strtolower(trim((string) ($row['product_theme'] ?? '')));
                $themeMatched = $theme !== '' && str_contains($haystack, $theme);

                if ($matchedSpecific->isEmpty() && $matchedGeneric->isEmpty() && ! $themeMatched) {
                    return null;
                }

                $matchScore = min(
                    100.0,
                    30.0
                    + ($matchedSpecific->count() * 20.0)
                    + ($matchedGeneric->count() * 6.0)
                    + ($themeMatched ? 18.0 : 0.0),
                );
                $opportunity = is_numeric(data_get($row, 'scores.opportunity'))
                    ? (float) data_get($row, 'scores.opportunity')
                    : 0.0;
                $weightedOpportunity = round(
                    $opportunity * (0.65 + (($matchScore / 100.0) * 0.35)),
                    2,
                );

                return [
                    ...$row,
                    'product_match_score' => round($matchScore, 2),
                    'matched_terms' => $matchedSpecific
                        ->merge($matchedGeneric)
                        ->unique()
                        ->values()
                        ->all(),
                    'weighted_opportunity_score' => $weightedOpportunity,
                ];
            })
            ->filter()
            ->sortByDesc(static fn (array $row): array => [
                $row['weighted_opportunity_score'] ?? 0,
                $row['product_match_score'] ?? 0,
                $row['confidence'] ?? 0,
            ])
            ->take(6)
            ->values();

        if ($matched->isEmpty()) {
            return [
                'ready' => false,
                'reason' => 'The market matrix exists, but no row safely matches this selected product/creative.',
                'matched_rows' => [],
                'age_band_scores' => [],
                'best_age_bands' => [],
                'best_opportunity_score' => null,
            ];
        }

        $ageRows = $matched->flatMap(static function (array $row): array {
            return collect((array) ($row['age_bands'] ?? []))
                ->map(static fn ($band): array => [
                    'age_band' => (string) $band,
                    'score' => (float) ($row['weighted_opportunity_score'] ?? 0),
                    'confidence' => (float) ($row['confidence'] ?? 0),
                    'support_level' => (string) ($row['support_level'] ?? 'directional'),
                    'occasion' => (string) ($row['occasion'] ?? ''),
                    'buyer_context' => (string) ($row['buyer_context'] ?? ''),
                ])
                ->all();
        });

        $ageBandScores = $ageRows
            ->groupBy('age_band')
            ->map(function (Collection $group): array {
                $best = $group->sortByDesc('score')->first();

                return [
                    'age_band' => $best['age_band'],
                    'opportunity_score' => round((float) $best['score'], 2),
                    'confidence' => round((float) $group->max('confidence'), 2),
                    'support_level' => $group->contains(
                        static fn (array $row): bool => $row['support_level'] === 'strong_external',
                    ) ? 'strong_external' : 'directional',
                    'occasions' => $group->pluck('occasion')->filter()->unique()->take(4)->values()->all(),
                    'buyer_contexts' => $group->pluck('buyer_context')->filter()->unique()->take(3)->values()->all(),
                ];
            })
            ->sortByDesc('opportunity_score')
            ->values();

        return [
            'ready' => true,
            'matched_rows' => $matched->all(),
            'age_band_scores' => $ageBandScores->all(),
            'best_age_bands' => $ageBandScores->take(2)->pluck('age_band')->values()->all(),
            'best_opportunity_score' => $matched->max('weighted_opportunity_score'),
            'confidence' => round((float) $matched->max('confidence'), 2),
            'rule' => 'Scores are external product × audience hypotheses. They may rank tests but do not override verified tenant capabilities or sensitive-targeting rules.',
        ];
    }

    /** @return array<string,mixed> */
    private function competitorIntelligence(
        string $productName,
        array $candidate,
        array $market,
    ): array {
        $rows = is_array(data_get($market, 'summary.competitor_ad_observatory'))
            ? data_get($market, 'summary.competitor_ad_observatory')
            : [];

        if ($rows === []) {
            return [
                'ready' => false,
                'reason' => 'No source-validated competitor ad observations are available yet.',
                'patterns' => [],
            ];
        }

        $haystack = mb_strtolower(implode(' ', array_filter([
            $productName,
            (string) ($candidate['creative_direction'] ?? ''),
            (string) ($candidate['audience_hypothesis'] ?? ''),
        ])));
        $generic = [
            'flower', 'flowers', 'floral', 'bouquet', 'bouquets',
            'arrangement', 'arrangements', 'gift', 'gifts',
        ];

        $patterns = collect($rows)
            ->filter(static fn ($row): bool => is_array($row))
            ->map(function (array $row) use ($haystack, $generic): ?array {
                $theme = mb_strtolower(trim((string) ($row['product_theme'] ?? '')));
                $tokens = collect(
                    preg_split('/[^\p{L}\p{N}]+/u', $theme) ?: [],
                )
                    ->map(static fn ($token): string => trim((string) $token))
                    ->filter(static fn (string $token): bool => mb_strlen($token) >= 3)
                    ->unique()
                    ->values();

                $specific = $tokens->filter(
                    fn (string $token): bool => ! in_array($token, $generic, true)
                        && str_contains($haystack, $token),
                );
                $genericMatches = $tokens->filter(
                    fn (string $token): bool => in_array($token, $generic, true)
                        && str_contains($haystack, $token),
                );

                if ($specific->isEmpty() && $genericMatches->isEmpty()) {
                    return null;
                }

                $relevance = min(
                    100.0,
                    35.0
                    + ($specific->count() * 18.0)
                    + ($genericMatches->count() * 5.0),
                );
                $patternScore = is_numeric($row['pattern_score'] ?? null)
                    ? (float) $row['pattern_score']
                    : 0.0;

                return [
                    ...$row,
                    'relevance_score' => round($relevance, 2),
                    'weighted_pattern_score' => round(
                        $patternScore * (0.70 + (($relevance / 100.0) * 0.30)),
                        2,
                    ),
                ];
            })
            ->filter()
            ->sortByDesc(static fn (array $row): array => [
                $row['weighted_pattern_score'] ?? 0,
                $row['confidence'] ?? 0,
            ])
            ->take(6)
            ->values();

        if ($patterns->isEmpty()) {
            return [
                'ready' => false,
                'reason' => 'Competitor observations exist, but none safely matches this selected product/theme.',
                'patterns' => [],
            ];
        }

        $formatCounts = $patterns
            ->pluck('format')
            ->filter()
            ->countBy()
            ->sortDesc();
        $repeated = $patterns
            ->where('repetition_signal', 'repeated')
            ->count();

        return [
            'ready' => true,
            'patterns' => $patterns->all(),
            'dominant_formats' => $formatCounts->take(4)->all(),
            'repeated_patterns' => $repeated,
            'saturation_signal' => $repeated >= 3
                ? 'high_pattern_repetition'
                : ($repeated >= 1 ? 'some_pattern_repetition' : 'no_repetition_proven'),
            'rule' => 'Competitor activity is directional market evidence only. Repetition is not proof of profitability or ROAS.',
        ];
    }

    private function blendedPriorityScore(float $basePriority, mixed $audienceOpportunity): float
    {
        if (! is_numeric($audienceOpportunity)) {
            return round(max(0.0, min(100.0, $basePriority)), 2);
        }

        return round(max(0.0, min(
            100.0,
            ($basePriority * 0.65) + ((float) $audienceOpportunity * 0.35),
        )), 2);
    }

    private function marketIsStale(array $market): bool
    {
        $completedAt = trim((string) ($market['completed_at'] ?? ''));
        if ($completedAt === '') {
            return true;
        }

        try {
            return now()->diffInHours(\Carbon\CarbonImmutable::parse($completedAt), true) > 72;
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * @param array<string,array<string,mixed>> $fields
     * @param Collection<int,mixed> $marketSources
     * @param list<int> $assetIds
     * @param Collection<int,SocialSourceAsset> $assetMap
     * @return array<string,array<string,mixed>>
     */
    private function normalizeMetaFieldRecommendations(
        Tenant $tenant,
        array $fields,
        array $market,
        Collection $marketSources,
        array $assetIds,
        Collection $assetMap,
        ?float $dailyBudget,
        bool $metaConnectionReady,
        array $paidGrowthLearning,
    ): array {
        $sourceIndex = $marketSources
            ->filter(static fn ($source): bool => filled($source->source_url ?? null))
            ->keyBy(fn ($source): string => $this->fieldEvidenceUrlKey(
                (string) $source->source_url,
            ));

        $profile = $tenant->businessProfile()->first();
        $marketDemographics = is_array(
            data_get($market, 'summary.market_demographics'),
        ) ? data_get($market, 'summary.market_demographics') : [];
        $marketFieldResearch = collect(
            is_array(data_get($market, 'summary.meta_field_research'))
                ? data_get($market, 'summary.meta_field_research')
                : [],
        )
            ->filter(static fn ($row): bool => is_array($row) && filled($row['field_key'] ?? null))
            ->keyBy(static fn (array $row): string => (string) $row['field_key']);
        $learningPatterns = collect(
            is_array($paidGrowthLearning['reliable_field_patterns'] ?? null)
                ? $paidGrowthLearning['reliable_field_patterns']
                : [],
        )
            ->filter(static fn ($row): bool =>
                is_array($row)
                && filled($row['field_key'] ?? null)
                && filled($row['value'] ?? null)
            );

        $externalResearchFields = [
            'age_range',
            'gender',
            'languages',
            'audience_strategy',
            'detailed_targeting',
            'placements',
            'ad_format',
            'schedule',
            'copy_angle',
            'location',
        ];
        $metaDependentFields = [
            'campaign_objective',
            'buying_type',
            'conversion_location',
            'performance_goal',
            'audience_strategy',
            'detailed_targeting',
            'placements',
            'call_to_action',
        ];
        $assetDependentFields = ['placements', 'ad_format', 'creative_asset', 'copy_angle'];

        $normalized = [];

        foreach ($fields as $fieldKey => $field) {
            if (! is_string($fieldKey) || ! is_array($field)) {
                continue;
            }

            $marketField = $marketFieldResearch->get($fieldKey);
            $marketFieldUrls = is_array($marketField)
                && is_array($marketField['evidence_urls'] ?? null)
                    ? $marketField['evidence_urls']
                    : [];
            $urls = collect(array_merge(
                is_array($field['evidence_urls'] ?? null)
                    ? $field['evidence_urls']
                    : [],
                $marketFieldUrls,
            ))
                ->filter(static fn ($url): bool => is_string($url) && trim($url) !== '')
                ->map(static fn (string $url): string => trim($url))
                ->unique()
                ->take(8)
                ->values();

            $matchedSources = $urls
                ->map(fn (string $url) => $sourceIndex->get(
                    $this->fieldEvidenceUrlKey($url),
                ))
                ->filter()
                ->unique('id')
                ->values();

            $matchedUrls = $matchedSources
                ->pluck('source_url')
                ->filter()
                ->map(static fn ($url): string => (string) $url)
                ->values()
                ->all();

            $distinctDomains = $matchedSources
                ->map(static fn ($source): string => strtolower((string) (
                    parse_url((string) $source->source_url, PHP_URL_HOST) ?? ''
                )))
                ->filter()
                ->unique()
                ->count();

            $marketSupportLevel = is_array($marketField)
                ? (string) ($marketField['support_level'] ?? 'insufficient_evidence')
                : 'insufficient_evidence';
            $marketSourceTypes = is_array($marketField)
                && is_array($marketField['source_types'] ?? null)
                    ? $marketField['source_types']
                    : [];
            $normalizedFieldValue = mb_strtolower(trim((string) ($field['value'] ?? '')));
            $learningPattern = $learningPatterns->first(
                static fn (array $pattern): bool =>
                    (string) ($pattern['field_key'] ?? '') === $fieldKey
                    && mb_strtolower(trim((string) ($pattern['value'] ?? ''))) === $normalizedFieldValue,
            );

            $basis = [];
            if ($distinctDomains > 0 || $marketSupportLevel !== 'insufficient_evidence') {
                $basis[] = 'external_market';
            }
            if ($metaConnectionReady && in_array($fieldKey, $metaDependentFields, true)) {
                $basis[] = 'meta_capability';
            }
            if ($assetIds !== [] && in_array($fieldKey, $assetDependentFields, true)) {
                $basis[] = 'real_asset';
            }
            if ($fieldKey === 'budget_delivery' && $dailyBudget !== null) {
                $basis[] = 'user_constraint';
            }
            if ($fieldKey === 'location' && filled($profile?->city)) {
                $basis[] = 'tenant_verified';
            }
            if ($fieldKey === 'languages'
                && is_array($profile?->languages)
                && $profile->languages !== []) {
                $basis[] = 'tenant_verified';
            }
            if (in_array($fieldKey, ['schedule', 'copy_angle'], true)
                && $distinctDomains > 0) {
                $basis[] = 'seasonality';
            }
            if ($fieldKey === 'creative_asset' && $assetIds !== []) {
                $basis[] = 'real_asset';
            }
            if (is_array($learningPattern)) {
                $basis[] = 'first_party_performance';
            }

            $basis = array_values(array_unique($basis));
            $level = 'hypothesis';

            if ($fieldKey === 'age_range') {
                $demographicLevel = (string) (
                    $marketDemographics['verification_level'] ?? 'insufficient_evidence'
                );
                $serverVerified = (bool) (
                    $marketDemographics['server_verified'] ?? false
                );

                $level = match (true) {
                    $demographicLevel === 'verified_segment' && $serverVerified => 'verified',
                    $demographicLevel === 'directional_segment' => 'directional',
                    default => 'hypothesis',
                };
            } elseif ($fieldKey === 'creative_asset') {
                $existingAssetCount = collect($assetIds)
                    ->filter(fn (int $id): bool => $assetMap->has($id))
                    ->count();
                $level = $existingAssetCount === count($assetIds) && $existingAssetCount > 0
                    ? 'verified'
                    : 'blocked';
            } elseif ($fieldKey === 'budget_delivery') {
                $level = $dailyBudget !== null
                    ? 'verified'
                    : ($marketSupportLevel !== 'insufficient_evidence' ? 'directional' : 'hypothesis');
            } elseif ($fieldKey === 'location') {
                $recommendedValue = mb_strtolower(trim((string) ($field['value'] ?? '')));
                $verifiedCity = mb_strtolower(trim((string) ($profile?->city ?? '')));
                $level = $verifiedCity !== '' && str_contains($recommendedValue, $verifiedCity)
                    ? 'verified'
                    : ($marketSupportLevel !== 'insufficient_evidence' || $distinctDomains >= 2
                        ? 'directional'
                        : 'hypothesis');
            } elseif (in_array($fieldKey, ['placements', 'ad_format'], true)
                && $assetIds === []) {
                $level = 'blocked';
            } elseif ($fieldKey === 'detailed_targeting') {
                $level = $marketSupportLevel !== 'insufficient_evidence' || $distinctDomains >= 2
                    ? 'directional'
                    : 'hypothesis';
            } elseif (in_array($fieldKey, $externalResearchFields, true)) {
                $level = $marketSupportLevel !== 'insufficient_evidence' || $distinctDomains >= 2
                    ? 'directional'
                    : 'hypothesis';
            } elseif (in_array($fieldKey, $metaDependentFields, true)) {
                $level = $metaConnectionReady
                    || $marketSupportLevel !== 'insufficient_evidence'
                    || $distinctDomains >= 2
                        ? 'directional'
                        : 'hypothesis';
            } else {
                $level = $marketSupportLevel !== 'insufficient_evidence' || $distinctDomains >= 2
                    ? 'directional'
                    : 'hypothesis';
            }

            if (is_array($learningPattern)
                && $level === 'hypothesis'
                && ($learningPattern['confidence'] ?? 'low') !== 'low') {
                $level = 'directional';
            }

            $confidence = $this->score($field['confidence'] ?? null) ?? 0.0;
            $confidenceCap = match ($level) {
                'verified' => 100.0,
                'directional' => 85.0,
                'hypothesis' => 65.0,
                'blocked' => 25.0,
                default => 65.0,
            };
            $confidence = min($confidence, $confidenceCap);

            $caveat = trim((string) ($field['caveat'] ?? ''));
            $serverCaveat = match ($level) {
                'verified' => 'Server verification requirements are satisfied for this field.',
                'directional' => 'Supported for testing, but not proven to be the best-performing setting for Muse.',
                'hypothesis' => 'Evidence is not strong enough to call this field verified; treat it as a controlled test.',
                'blocked' => 'A required tenant asset, owner constraint or Meta capability is missing; do not execute this field as written.',
                default => '',
            };

            $normalized[$fieldKey] = [
                'value' => Str::limit(trim((string) ($field['value'] ?? '')), 1200, ''),
                'reason' => Str::limit(trim((string) ($field['reason'] ?? '')), 3000, ''),
                'evidence' => array_slice(
                    is_array($field['evidence'] ?? null) ? $field['evidence'] : [],
                    0,
                    5,
                ),
                'confidence' => round($confidence, 2),
                'verification_level' => $level,
                'verification_basis' => $basis,
                'evidence_urls' => $matchedUrls,
                'source_types' => array_values(array_slice(array_unique(array_filter(
                    array_merge(
                        is_array($field['source_types'] ?? null)
                            ? $field['source_types']
                            : [],
                        $marketSourceTypes,
                        is_array($learningPattern) ? ['first_party_performance'] : [],
                    ),
                    static fn ($value): bool => is_string($value) && $value !== '',
                )), 0, 8)),
                'caveat' => Str::limit(
                    trim($caveat.' '. $serverCaveat),
                    2000,
                    '',
                ),
                'alternative_test' => Str::limit(
                    trim((string) ($field['alternative_test'] ?? '')),
                    2500,
                    '',
                ),
                'evidence_source_domains' => $distinctDomains,
                'first_party_learning' => is_array($learningPattern) ? $learningPattern : null,
                'server_verified' => $level === 'verified',
            ];
        }

        return $normalized;
    }

    private function fieldEvidenceUrlKey(string $url): string
    {
        $parts = parse_url(trim($url));
        if (! is_array($parts) || ! isset($parts['host'])) {
            return '';
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
        $host = strtolower((string) $parts['host']);
        $path = rtrim((string) ($parts['path'] ?? ''), '/');

        return $scheme.'://'.$host.$path;
    }

    /** @return array{external_capability_required:bool,capability:string|null} */
    private function audienceRequirements(string $audienceType): array
    {
        return match ($audienceType) {
            'warm_engagement' => [
                'external_capability_required' => true,
                'capability' => 'meta_engagement_custom_audience',
            ],
            'website_retargeting' => [
                'external_capability_required' => true,
                'capability' => 'verified_meta_pixel_or_dataset',
            ],
            'customer_repeat' => [
                'external_capability_required' => true,
                'capability' => 'lawful_customer_custom_audience',
            ],
            'customer_seed_expansion' => [
                'external_capability_required' => true,
                'capability' => 'lawful_seed_and_meta_expansion',
            ],
            default => [
                'external_capability_required' => false,
                'capability' => null,
            ],
        };
    }

    /**
     * @param list<int> $assetIds
     * @param Collection<int,SocialSourceAsset> $assetMap
     */
    private function mediaProductMatch(
        string $productName,
        array $assetIds,
        Collection $assetMap,
    ): bool {
        if ($assetIds === []) {
            return false;
        }

        $generic = [
            'flower', 'flowers', 'floral', 'bouquet', 'bouquets',
            'arrangement', 'arrangements', 'gift', 'gifting',
            'premium', 'large', 'small', 'medium', 'mixed',
            'hand', 'tied', 'handtied', 'fresh', 'beautiful',
        ];

        $tokens = collect(
            preg_split(
                '/[^\\p{L}\\p{N}]+/u',
                mb_strtolower(trim($productName)),
            ) ?: [],
        )
            ->map(static fn ($token): string => trim((string) $token))
            ->filter(static fn (string $token): bool =>
                mb_strlen($token) >= 3
                && ! in_array($token, $generic, true)
            )
            ->unique()
            ->values();

        if ($tokens->isEmpty()) {
            return false;
        }

        $haystack = collect($assetIds)
            ->map(fn (int $id): ?SocialSourceAsset => $assetMap->get($id))
            ->filter()
            ->map(static function (SocialSourceAsset $asset): string {
                $metadata = is_array($asset->metadata) ? $asset->metadata : [];
                $image = is_array($metadata['image_profile'] ?? null)
                    ? $metadata['image_profile']
                    : [];
                $video = is_array($metadata['video_profile'] ?? null)
                    ? $metadata['video_profile']
                    : [];
                $profile = $image !== [] ? $image : $video;

                $entities = collect(
                    is_array($profile['business_entities'] ?? null)
                        ? $profile['business_entities']
                        : [],
                )
                    ->filter(static fn ($row): bool => is_array($row))
                    ->pluck('name')
                    ->filter()
                    ->implode(' ');

                $attributes = collect(
                    is_array($profile['business_attributes'] ?? null)
                        ? $profile['business_attributes']
                        : [],
                )
                    ->filter(static fn ($row): bool => is_array($row))
                    ->map(static fn (array $row): string =>
                        trim((string) ($row['value'] ?? ''))
                    )
                    ->filter()
                    ->implode(' ');

                return mb_strtolower(implode(' ', [
                    (string) $asset->title,
                    (string) $asset->alt_text,
                    implode(' ', is_array($asset->tags) ? $asset->tags : []),
                    (string) ($profile['summary'] ?? ''),
                    (string) ($profile['domain_summary'] ?? ''),
                    $entities,
                    $attributes,
                ]));
            })
            ->implode(' ');

        return $tokens->contains(
            static fn (string $token): bool => str_contains($haystack, $token),
        );
    }

    private function verifiedProductMatch(
        string $productName,
        Collection $verifiedTitles,
    ): bool {
        $needle = mb_strtolower(trim($productName));
        if ($needle === '') {
            return false;
        }

        return $verifiedTitles->contains(
            static fn (string $title): bool =>
                $title === $needle
                || str_contains($title, $needle)
                || str_contains($needle, $title),
        );
    }

    private function score(mixed $value): ?float
    {
        if (! is_numeric($value)) {
            return null;
        }

        return round(max(0.0, min(100.0, (float) $value)), 2);
    }

    private function enum(mixed $value, array $allowed, string $fallback): string
    {
        return is_string($value) && in_array($value, $allowed, true)
            ? $value
            : $fallback;
    }
}
