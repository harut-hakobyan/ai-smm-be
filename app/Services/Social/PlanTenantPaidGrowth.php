<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\BusinessKnowledgeItem;
use App\Models\MarketIntelligenceRun;
use App\Models\MetaAdsConnection;
use App\Models\PaidGrowthPlan;
use App\Models\PaidGrowthPlanItem;
use App\Models\PaidGrowthRun;
use App\Models\SocialRevenueIntelligenceRun;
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
        private readonly BuildSalesAttributionIntelligence $salesAttribution,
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
        $revenueRun = SocialRevenueIntelligenceRun::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'completed')
            ->whereNotNull('result')
            ->latest('completed_at')
            ->latest('id')
            ->first();

        if (! $revenueRun) {
            throw new RuntimeException(
                'Run Revenue Intelligence successfully before creating a Paid Growth plan.',
            );
        }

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

        if ($verifiedProducts->isEmpty()) {
            throw new RuntimeException(
                'Paid Growth requires at least one verified product or service in Business Knowledge.',
            );
        }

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
        $sales = $this->salesAttribution->build($tenant, 180);

        $run = $existingRun ?? new PaidGrowthRun();
        $run->forceFill([
            'tenant_id' => $tenant->id,
            'social_revenue_intelligence_run_id' => $revenueRun->id,
            'market_intelligence_run_id' => $marketRun?->id,
            'status' => 'running',
            'trigger' => Str::limit($trigger, 32, ''),
            'request' => [
                'daily_test_budget' => $dailyBudget,
                'currency' => $currency,
                'max_items' => $maxItems,
                'execution_mode' => 'planning_only',
            ],
            'context_snapshot' => [
                'revenue_run_id' => $revenueRun->id,
                'market_run_id' => $marketRun?->id,
                'verified_products' => $verifiedProducts->map(
                    static fn (BusinessKnowledgeItem $item): array => [
                        'id' => $item->id,
                        'kind' => $item->kind,
                        'title' => $item->title,
                        'verified_at' => $item->verified_at?->toIso8601String(),
                    ],
                )->values()->all(),
                'sales_measurement_readiness' => $sales['measurement_readiness'] ?? [],
                'market_ready' => $market['ready'] ?? false,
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
                    'revenue_intelligence' => $revenueRun->result ?? [],
                    'external_market_intelligence' => $market,
                    'sales_attribution' => $sales,
                    'audience_intelligence' => $context['audience_intelligence'] ?? [],
                    'conversation_intelligence' => $context['conversation_intelligence'] ?? [],
                    'visual_intelligence' => $context['visual_intelligence'] ?? [],
                    'publication_performance_intelligence' => $context['publication_performance_intelligence'] ?? [],
                    'source_media_inventory' => $context['source_media_inventory'] ?? [],
                    'available_paid_creative_assets' => $this->assetRows($assets),
                    'planning_constraints' => [
                        'execution_mode' => 'planning_only',
                        'max_items' => $maxItems,
                        'daily_test_budget' => $dailyBudget,
                        'currency' => $currency,
                        'allowed_audience_types' => [
                            'broad_acquisition',
                            'warm_engagement',
                            'website_retargeting',
                            'customer_repeat',
                            'customer_seed_expansion',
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
                        'human_approval_required' => true,
                        'real_money_execution_allowed' => false,
                    ],
                ],
                (string) config(
                    'social.openai.paid_growth.model',
                    config('social.openai.director.model', 'gpt-5.6'),
                ),
                'high',
                8000,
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
            ->filter(function ($candidate) use ($verifiedTitles): bool {
                if (! is_array($candidate)) {
                    return false;
                }

                return $this->verifiedProductMatch(
                    trim((string) ($candidate['product_name'] ?? '')),
                    $verifiedTitles,
                );
            })
            ->values();

        if ($eligibleItems->isEmpty()) {
            throw new RuntimeException(
                'Paid Growth Agent produced no items that matched verified tenant products.',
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

                $audienceType = $this->enum(
                    $candidate['audience_type'] ?? null,
                    [
                        'broad_acquisition',
                        'warm_engagement',
                        'website_retargeting',
                        'customer_repeat',
                        'customer_seed_expansion',
                    ],
                    'broad_acquisition',
                );

                $requirements = $this->audienceRequirements($audienceType);
                $readiness = $assetIds === []
                    ? 'waiting_for_asset'
                    : (! $metaConnectionReady
                        ? 'needs_meta_capability'
                        : ($requirements['external_capability_required']
                            ? 'needs_meta_capability'
                            : 'planning_only'));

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
                    'product_key' => Str::limit(Str::slug($productName, '_'), 191, '') ?: null,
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
                    'priority_score' => $this->score(
                        $candidate['priority_score'] ?? null,
                    ) ?? 0.0,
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
                        'requires_verified_tenant_product' => true,
                        'requires_real_tenant_media' => true,
                        'no_sensitive_targeting' => true,
                        'no_cross_tenant_private_data' => true,
                        'no_invented_price_offer_stock_or_delivery' => true,
                    ],
                ]);

                $saved++;
            }

            $run->forceFill([
                'status' => 'completed',
                'result' => [
                    'plan_uuid' => $plan->uuid,
                    'items' => $saved,
                    'summary' => $plan->summary,
                    'confidence' => $plan->confidence,
                    'execution_mode' => 'planning_only',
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
                                    'repeat_order',
                                    'upsell',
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
                                    'repeat_orders',
                                    'purchase_intent',
                                ],
                            ],
                            'audience_type' => [
                                'type' => 'string',
                                'enum' => [
                                    'broad_acquisition',
                                    'warm_engagement',
                                    'website_retargeting',
                                    'customer_repeat',
                                    'customer_seed_expansion',
                                ],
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
Act as a senior paid-growth strategist for one isolated business tenant.

Build a ranked planning-only paid acquisition and retargeting portfolio. Your job is to answer:
1) which VERIFIED tenant product/service is commercially strongest,
2) which broad commercial audience segment should be tested,
3) which REAL tenant-owned media assets best support the test,
4) what conversion goal and destination should be used,
5) how the supplied user budget should be distributed.

Hard execution boundary:
- You are planning only. You cannot create, edit, enable, pause or spend on ads.
- Never claim that a campaign, audience or ad was created.
- Never invent an ad-account capability.
- human approval and a separate Meta Ads connection are required before execution.

Factual authority:
- verified_products_and_services is the only authority for what the tenant sells.
- available_paid_creative_assets is the only allowed source for creative_asset_ids.
- External market intelligence is evidence and hypothesis support, never tenant product/stock/price/offer authority.
- Revenue Intelligence and attributed orders are stronger tenant-specific commercial evidence than engagement.
- Never invent prices, discounts, stock, availability, guarantees, delivery promises, testimonials or operational claims.

Commercial priority:
- Optimize toward orders and revenue first.
- Prefer verified conversion/order evidence over clicks, likes or reach.
- Use external market demand, timing and competition to improve which verified products are tested.
- Use organic performance only as supporting evidence when conversion evidence is sparse.
- Do not force a market opportunity when tenant evidence contradicts it.
- Separate exploit tests (proven tenant evidence) from exploration tests (credible market opportunity).

Audience rules:
- audience_hypothesis must describe a commercial segment, intent/context or first-party relationship, never named people.
- Never target or infer sensitive personal characteristics including race, ethnicity, religion, health, disability, sexual orientation, political beliefs, union membership or similarly sensitive traits.
- Never use another tenant's private data.
- broad_acquisition is the default for finding new customers when first-party targeting capabilities are not verified.
- warm_engagement requires Meta engagement-audience capability before execution.
- website_retargeting requires verified website pixel/event capability before execution.
- customer_repeat requires a lawful first-party customer audience and appropriate permissions before execution.
- customer_seed_expansion requires a lawful first-party seed audience and Meta capability before execution.
- Because current planning_constraints say these external capabilities are unavailable, such audience types may be recommended as future tests but must be understood as not executable yet.
- Geography must stay within the supplied tenant market/business service area evidence. Do not invent a city or delivery area.

Creative rules:
- Select only asset IDs present in available_paid_creative_assets.
- Prefer assets that visibly match the verified product and have sufficient analysis confidence.
- If no real matching asset exists, return an empty creative_asset_ids list and state the missing asset in assumptions.
- Do not recommend AI-generated substitute products.

Budget rules:
- If planning_constraints.daily_test_budget is null, allocate budget_share_percent only; do not invent a currency amount.
- If a daily budget is provided, budget_share_percent across selected items should total approximately 100%.
- Favor measured winners but reserve controlled exploration when evidence supports it.
- Do not recommend automatic budget increases, real spend or scaling actions in this planning-only stage.

Evidence:
- Every item must cite concrete supplied evidence strings.
- Distinguish measured tenant evidence, external market evidence and assumptions.
- Lower confidence when data is sparse, conflicting or capability-dependent.
PROMPT;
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
