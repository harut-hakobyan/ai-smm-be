<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\BusinessKnowledgeItem;
use App\Models\MarketIntelligenceRun;
use App\Models\MarketIntelligenceSignal;
use App\Models\MarketOpportunity;
use App\Models\MarketSourceEvidence;
use App\Models\SocialSourceAsset;
use App\Models\Tenant;
use App\Services\OpenAI\OpenAiWebSearchStructuredResponsesClient;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class RefreshTenantMarketIntelligence
{
    public function __construct(
        private readonly OpenAiWebSearchStructuredResponsesClient $openai,
    ) {}

    /** @return array<string,mixed> */
    public function refresh(Tenant $tenant, string $trigger = 'manual'): array
    {
        $profile = $tenant->businessProfile()->first();

        if (! $profile) {
            return [
                'status' => 'no_business_profile',
                'sources' => 0,
                'signals' => 0,
                'opportunities' => 0,
            ];
        }

        $settings = $tenant->settings()->firstOrCreate(
            ['tenant_id' => $tenant->id],
            [],
        );

        $knowledge = BusinessKnowledgeItem::query()
            ->where('tenant_id', $tenant->id)
            ->where('active', true)
            ->whereNotNull('verified_at')
            ->whereIn('kind', ['product', 'service', 'offer', 'fact', 'faq'])
            ->latest('verified_at')
            ->limit(80)
            ->get();

        $verifiedProducts = $knowledge
            ->whereIn('kind', ['product', 'service'])
            ->map(static fn (BusinessKnowledgeItem $item): array => [
                'id' => $item->id,
                'kind' => $item->kind,
                'title' => trim((string) $item->title),
                'content' => Str::limit(trim((string) $item->content), 700, ''),
                'language' => $item->language,
            ])
            ->filter(static fn (array $item): bool => $item['title'] !== '')
            ->values()
            ->all();

        $otherKnowledge = $knowledge
            ->whereNotIn('kind', ['product', 'service'])
            ->map(static fn (BusinessKnowledgeItem $item): array => [
                'kind' => $item->kind,
                'title' => trim((string) $item->title),
                'content' => Str::limit(trim((string) $item->content), 500, ''),
                'language' => $item->language,
            ])
            ->values()
            ->all();

        $mediaSummary = SocialSourceAsset::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'active')
            ->where('ai_enabled', true)
            ->latest('id')
            ->limit(80)
            ->get(['id', 'asset_type', 'title', 'tags', 'metadata'])
            ->map(static function (SocialSourceAsset $asset): array {
                $metadata = is_array($asset->metadata) ? $asset->metadata : [];
                $image = is_array($metadata['image_profile'] ?? null)
                    ? $metadata['image_profile']
                    : [];
                $video = is_array($metadata['video_profile'] ?? null)
                    ? $metadata['video_profile']
                    : [];
                $profile = $image !== [] ? $image : $video;
                $entities = is_array($profile['business_entities'] ?? null)
                    ? $profile['business_entities']
                    : [];

                $entityNames = collect($entities)
                    ->filter(static fn ($row): bool => is_array($row))
                    ->map(static fn (array $row): string =>
                        trim((string) ($row['name'] ?? ''))
                    )
                    ->filter()
                    ->unique()
                    ->take(12)
                    ->values()
                    ->all();

                $productTypes = collect($entities)
                    ->filter(static fn ($row): bool =>
                        is_array($row)
                        && in_array(
                            (string) ($row['category'] ?? ''),
                            ['arrangement_type', 'flower_type', 'product_type'],
                            true,
                        )
                    )
                    ->map(static fn (array $row): string =>
                        trim((string) ($row['name'] ?? ''))
                    )
                    ->filter()
                    ->unique()
                    ->take(12)
                    ->values()
                    ->all();

                return [
                    'id' => $asset->id,
                    'asset_type' => $asset->asset_type,
                    'title' => $asset->title,
                    'tags' => array_slice(
                        is_array($profile['tags'] ?? null)
                            ? $profile['tags']
                            : (is_array($asset->tags) ? $asset->tags : []),
                        0,
                        12,
                    ),
                    'summary' => $profile['summary'] ?? null,
                    'domain_summary' => $profile['domain_summary'] ?? null,
                    'detected_subjects' => $entityNames,
                    'product_types' => $productTypes,
                    'occasion_fit' => array_slice(
                        is_array($profile['occasion_fit'] ?? null)
                            ? $profile['occasion_fit']
                            : [],
                        0,
                        10,
                    ),
                    'business_entities' => array_slice($entities, 0, 12),
                    'business_attributes' => array_slice(
                        is_array($profile['business_attributes'] ?? null)
                            ? $profile['business_attributes']
                            : [],
                        0,
                        10,
                    ),
                    'profile_confidence' => $profile['confidence'] ?? null,
                ];
            })
            ->values()
            ->all();

        $market = [
            'country' => $settings->market_country,
            'region' => $settings->market_region,
            'city' => $settings->market_city ?: $profile->city,
        ];

        $run = MarketIntelligenceRun::query()->create([
            'tenant_id' => $tenant->id,
            'status' => 'running',
            'trigger' => Str::limit($trigger, 32, ''),
            'market_country' => $settings->market_country,
            'market_region' => $settings->market_region,
            'market_city' => $settings->market_city ?: $profile->city,
            'industry' => Str::limit((string) $profile->industry, 191, ''),
            'category' => $this->category($verifiedProducts, (string) $profile->industry),
            'request' => [
                'lookback_days' => (int) config('social.openai.market.lookback_days', 30),
                'market' => $market,
                'verified_product_count' => count($verifiedProducts),
                'media_asset_count' => count($mediaSummary),
            ],
            'started_at' => now(),
        ]);

        try {
            $response = $this->openai->generate(
                'tenant_external_market_intelligence',
                $this->schema(),
                $this->instructions(),
                [
                    'analysis_date' => now($tenant->timezone)->toDateString(),
                    'lookback_days' => (int) config('social.openai.market.lookback_days', 30),
                    'market' => $market,
                    'business' => [
                        'business_name' => $profile->business_name,
                        'industry' => $profile->industry,
                        'description' => Str::limit((string) $profile->description, 2500, ''),
                        'city' => $profile->city,
                        'languages' => $profile->languages ?? [],
                        'goals' => $profile->goals ?? [],
                    ],
                    'verified_products_and_services' => $verifiedProducts,
                    'verified_business_context' => $otherKnowledge,
                    'available_media_summary' => $mediaSummary,
                    'research_objective' => [
                        'find_external_demand' => true,
                        'find_competitor_patterns' => true,
                        'find_visible_price_and_offer_patterns' => true,
                        'find_seasonal_and_occasion_demand' => true,
                        'forecast_occasion_demand_windows' => true,
                        'find_market_gaps' => true,
                        'find_buyer_segment_hypotheses' => true,
                        'find_verified_age_segments' => true,
                        'build_product_audience_occasion_matrix' => true,
                        'score_product_audience_purchase_intent' => true,
                        'compare_social_platform_age_distribution' => true,
                        'compare_ecommerce_and_gifting_age_distribution' => true,
                        'find_gender_and_language_distribution' => true,
                        'find_commercial_interest_and_audience_themes' => true,
                        'find_channel_and_placement_patterns' => true,
                        'find_ad_format_patterns' => true,
                        'find_public_conversion_paths_and_cta_patterns' => true,
                        'find_schedule_and_daypart_signals' => true,
                        'find_public_media_buying_and_budget_benchmarks' => true,
                        'find_copy_and_offer_angle_patterns' => true,
                        'build_competitor_ad_observatory' => true,
                        'inspect_public_meta_ad_library_when_available' => true,
                        'inspect_public_competitor_and_category_social_signals' => true,
                        'prioritize_orders_and_revenue' => true,
                    ],
                ],
                (string) config(
                    'social.openai.market.model',
                    config('social.openai.director.model', 'gpt-5.6'),
                ),
                $market,
                'medium',
                7500,
            );

            return $this->persist(
                $tenant,
                $run,
                $response,
                $verifiedProducts,
            );
        } catch (Throwable $exception) {
            $message = Str::limit($exception->getMessage(), 4000, '');

            $run->forceFill([
                'status' => 'failed',
                'error' => $message,
                'completed_at' => now(),
            ])->save();

            throw $exception;
        }
    }

    /**
     * @param array{data:array<string,mixed>,sources:list<array<string,mixed>>,queries:list<string>} $response
     * @param list<array<string,mixed>> $verifiedProducts
     * @return array<string,mixed>
     */
    private function persist(
        Tenant $tenant,
        MarketIntelligenceRun $run,
        array $response,
        array $verifiedProducts,
    ): array {
        $data = $response['data'];
        $sources = array_slice(
            $response['sources'],
            0,
            (int) config('social.openai.market.max_sources', 40),
        );

        return DB::transaction(function () use (
            $tenant,
            $run,
            $data,
            $sources,
            $response,
            $verifiedProducts,
        ): array {
            $sourceMap = [];

            foreach ($sources as $source) {
                $url = trim((string) ($source['url'] ?? ''));
                if ($url === '') {
                    continue;
                }

                $key = $this->urlKey($url);
                if ($key === '' || isset($sourceMap[$key])) {
                    continue;
                }

                $host = parse_url($url, PHP_URL_HOST);
                $credibilityScore = $this->sourceCredibility($url, $source);
                $row = MarketSourceEvidence::query()->create([
                    'tenant_id' => $tenant->id,
                    'market_intelligence_run_id' => $run->id,
                    'source_type' => 'web_search',
                    'source_name' => is_string($host) ? Str::lower($host) : null,
                    'source_url' => $url,
                    'source_hash' => hash('sha256', $key),
                    'title' => Str::limit(trim((string) ($source['title'] ?? '')), 500, '') ?: null,
                    'observed_at' => now(),
                    'credibility_score' => $credibilityScore,
                    'metadata' => [
                        'credibility_band' => $credibilityScore >= 85
                            ? 'high_authority'
                            : ($credibilityScore >= 65 ? 'established_or_primary' : 'supporting'),
                        'provider' => 'openai_web_search',
                        'source_type' => $source['type'] ?? 'web',
                    ],
                ]);

                $sourceMap[$key] = $row;
            }

            $minSources = (int) config('social.openai.market.min_distinct_sources', 3);
            $signalCount = 0;

            foreach ((array) ($data['signals'] ?? []) as $candidate) {
                if (! is_array($candidate)) {
                    continue;
                }

                $evidenceRows = $this->evidenceRows(
                    (array) ($candidate['evidence_urls'] ?? []),
                    $sourceMap,
                );

                if ($this->distinctDomains($evidenceRows) < min(2, $minSources)) {
                    continue;
                }

                MarketIntelligenceSignal::query()->create([
                    'tenant_id' => $tenant->id,
                    'market_intelligence_run_id' => $run->id,
                    'signal_type' => $this->enum(
                        $candidate['signal_type'] ?? null,
                        [
                            'demand', 'competitor', 'pricing', 'promotion',
                            'creative', 'occasion', 'seasonality', 'saturation',
                            'market_gap', 'audience', 'channel', 'other',
                        ],
                        'other',
                    ),
                    'subject_key' => Str::limit(
                        Str::slug((string) ($candidate['subject_key'] ?? ''), '_'),
                        191,
                        '',
                    ) ?: null,
                    'title' => Str::limit(
                        trim((string) ($candidate['title'] ?? 'Market signal')),
                        500,
                        '',
                    ),
                    'direction' => $this->enum(
                        $candidate['direction'] ?? null,
                        ['rising', 'stable', 'falling', 'mixed', 'unknown'],
                        'unknown',
                    ),
                    'score' => $this->score($candidate['score'] ?? null),
                    'confidence' => $this->score($candidate['confidence'] ?? null),
                    'insight' => Str::limit(
                        trim((string) ($candidate['insight'] ?? '')),
                        4000,
                        '',
                    ) ?: null,
                    'evidence_source_ids' => $evidenceRows
                        ->pluck('id')
                        ->values()
                        ->all(),
                    'metadata' => [
                        'evidence_urls' => $evidenceRows
                            ->pluck('source_url')
                            ->values()
                            ->all(),
                    ],
                    'observed_at' => now(),
                    'expires_at' => now()->addDays(
                        max(2, min(
                            45,
                            (int) config('social.openai.market.lookback_days', 30),
                        )),
                    ),
                ]);

                $signalCount++;
            }

            $verifiedTitles = collect($verifiedProducts)
                ->pluck('title')
                ->filter()
                ->map(static fn ($title): string => mb_strtolower(trim((string) $title)))
                ->values();

            $opportunityCount = 0;
            $opportunityConfidences = [];

            foreach ((array) ($data['opportunities'] ?? []) as $candidate) {
                if (! is_array($candidate)) {
                    continue;
                }

                $evidenceRows = $this->evidenceRows(
                    (array) ($candidate['evidence_urls'] ?? []),
                    $sourceMap,
                );
                $distinctDomains = $this->distinctDomains($evidenceRows);

                if ($distinctDomains < $minSources) {
                    continue;
                }

                $productName = trim((string) ($candidate['product_name'] ?? ''));
                $declaredMatch = ($candidate['tenant_product_match'] ?? false) === true;
                $verifiedMatch = $declaredMatch
                    && $this->verifiedProductMatch($productName, $verifiedTitles);

                $demand = $this->score($candidate['demand_score'] ?? null) ?? 0.0;
                $competition = $this->score($candidate['competition_score'] ?? null) ?? 50.0;
                $productFit = $verifiedMatch
                    ? ($this->score($candidate['product_fit_score'] ?? null) ?? 0.0)
                    : min(35.0, $this->score($candidate['product_fit_score'] ?? null) ?? 0.0);
                $timing = $this->score($candidate['timing_score'] ?? null) ?? 0.0;
                $confidence = $this->score($candidate['confidence'] ?? null) ?? 0.0;
                $evidenceQuality = min(
                    100.0,
                    30.0 + ($evidenceRows->count() * 8.0) + ($distinctDomains * 10.0),
                );

                $baseScore =
                    ($demand * 0.30)
                    + ($productFit * 0.25)
                    + ($timing * 0.20)
                    + ((100.0 - $competition) * 0.15)
                    + ($evidenceQuality * 0.10);

                $opportunityScore = round(
                    $baseScore * (0.65 + (($confidence / 100.0) * 0.35)),
                    2,
                );

                $adEligible = $verifiedMatch
                    && $confidence >= 60
                    && $opportunityScore >= 55;

                MarketOpportunity::query()->create([
                    'tenant_id' => $tenant->id,
                    'market_intelligence_run_id' => $run->id,
                    'status' => 'active',
                    'opportunity_type' => $this->enum(
                        $candidate['opportunity_type'] ?? null,
                        ['sell_now', 'test_existing', 'market_gap', 'watch'],
                        'watch',
                    ),
                    'product_key' => Str::limit(
                        Str::slug($productName, '_'),
                        191,
                        '',
                    ) ?: null,
                    'product_name' => Str::limit($productName, 300, '') ?: null,
                    'commercial_goal' => $this->enum(
                        $candidate['commercial_goal'] ?? null,
                        [
                            'direct_order', 'qualified_dm', 'website_order',
                            'repeat_order', 'upsell', 'product_discovery',
                        ],
                        'product_discovery',
                    ),
                    'demand_score' => $demand,
                    'competition_score' => $competition,
                    'product_fit_score' => $productFit,
                    'timing_score' => $timing,
                    'opportunity_score' => $opportunityScore,
                    'confidence' => $confidence,
                    'audience_hypothesis' => Str::limit(
                        trim((string) ($candidate['audience_hypothesis'] ?? '')),
                        5000,
                        '',
                    ) ?: null,
                    'offer_hypothesis' => Str::limit(
                        trim((string) ($candidate['offer_hypothesis'] ?? '')),
                        4000,
                        '',
                    ) ?: null,
                    'creative_hypothesis' => Str::limit(
                        trim((string) ($candidate['creative_hypothesis'] ?? '')),
                        4000,
                        '',
                    ) ?: null,
                    'recommended_action' => Str::limit(
                        trim((string) ($candidate['recommended_action'] ?? '')),
                        4000,
                        '',
                    ) ?: null,
                    'evidence' => $evidenceRows
                        ->map(static fn (MarketSourceEvidence $row): array => [
                            'source_id' => $row->id,
                            'url' => $row->source_url,
                            'title' => $row->title,
                            'domain' => $row->source_name,
                        ])
                        ->values()
                        ->all(),
                    'constraints' => [
                        'tenant_product_match' => $verifiedMatch,
                        'declared_tenant_product_match' => $declaredMatch,
                        'ad_eligible' => $adEligible,
                        'requires_verified_product' => ! $verifiedMatch,
                        'requires_real_media' => true,
                        'do_not_invent_price_offer_stock_or_delivery' => true,
                        'product_match_basis' => Str::limit(
                            trim((string) ($candidate['product_match_basis'] ?? '')),
                            1200,
                            '',
                        ),
                    ],
                    'valid_until' => now()->addDays(
                        max(2, min(
                            30,
                            (int) ($candidate['valid_for_days'] ?? 14),
                        )),
                    ),
                ]);

                $opportunityCount++;
                $opportunityConfidences[] = $confidence;
            }

            $confidence = $opportunityConfidences !== []
                ? round(array_sum($opportunityConfidences) / count($opportunityConfidences), 2)
                : null;

            $marketDemographics = is_array($data['market_demographics'] ?? null)
                ? $data['market_demographics']
                : [];
            $demographicEvidenceRows = $this->evidenceRows(
                is_array($marketDemographics['evidence_urls'] ?? null)
                    ? $marketDemographics['evidence_urls']
                    : [],
                $sourceMap,
            );
            $demographicDistinctDomains = $this->distinctDomains($demographicEvidenceRows);
            $demographicAverageCredibility = $this->averageCredibility($demographicEvidenceRows);
            $demographicSourceTypes = collect(
                is_array($marketDemographics['source_types'] ?? null)
                    ? $marketDemographics['source_types']
                    : [],
            )
                ->filter(static fn ($value): bool => is_string($value))
                ->values()
                ->all();
            $hasStrongDemographicSource = collect($demographicSourceTypes)->contains(
                static fn (string $type): bool => in_array(
                    $type,
                    [
                        'platform_ad_api',
                        'social_platform_statistics',
                        'ecommerce_research',
                        'gifting_survey',
                        'industry_report',
                    ],
                    true,
                ),
            );
            $requestedVerificationLevel = (string) (
                $marketDemographics['verification_level'] ?? 'insufficient_evidence'
            );

            $marketDemographics['verification_level'] = match (true) {
                $requestedVerificationLevel === 'verified_segment'
                    && $demographicDistinctDomains >= 3
                    && $demographicAverageCredibility >= 65
                    && $hasStrongDemographicSource => 'verified_segment',
                $demographicDistinctDomains >= 2 => 'directional_segment',
                default => 'insufficient_evidence',
            };
            $marketDemographics['server_verified'] =
                $marketDemographics['verification_level'] === 'verified_segment';
            $marketDemographics['distinct_source_domains'] = $demographicDistinctDomains;
            $marketDemographics['source_quality_score'] = $demographicAverageCredibility;
            $marketDemographics['evidence'] = $demographicEvidenceRows
                ->map(static fn (MarketSourceEvidence $row): array => [
                    'source_id' => $row->id,
                    'url' => $row->source_url,
                    'title' => $row->title,
                    'domain' => $row->source_name,
                ])
                ->values()
                ->all();

            if ($marketDemographics['verification_level'] === 'insufficient_evidence') {
                $marketDemographics['recommended_age_range'] = '18–65+';
            }

            $occasionForecast = collect((array) ($data['occasion_forecast'] ?? []))
                ->filter(static fn ($row): bool => is_array($row))
                ->map(function (array $row) use ($sourceMap, $tenant): ?array {
                    $evidenceRows = $this->evidenceRows(
                        (array) ($row['evidence_urls'] ?? []),
                        $sourceMap,
                    );
                    $distinctDomains = $this->distinctDomains($evidenceRows);
                    if ($distinctDomains < 2) {
                        return null;
                    }
                    $averageCredibility = $this->averageCredibility($evidenceRows);

                    $start = $this->marketDate($row['demand_start_date'] ?? null, $tenant->timezone);
                    $peak = $this->marketDate($row['peak_date'] ?? null, $tenant->timezone);
                    $end = $this->marketDate($row['demand_end_date'] ?? null, $tenant->timezone);
                    if (! $start || ! $peak || ! $end || $start->gt($peak) || $peak->gt($end)) {
                        return null;
                    }

                    $today = CarbonImmutable::now($tenant->timezone)->startOfDay();
                    if ($end->lt($today) || $start->gt($today->addDays(180))) {
                        return null;
                    }

                    $confidence = $this->score($row['confidence'] ?? null) ?? 0.0;
                    $supportLevel = $distinctDomains >= 3 && $averageCredibility >= 65
                        ? 'strong_external'
                        : 'directional';
                    $confidence = min(
                        $confidence,
                        $supportLevel === 'strong_external' ? 92.0 : 82.0,
                    );
                    $reportedUrgency = $this->score($row['urgency_score'] ?? null) ?? 0.0;
                    $daysUntilStart = $today->diffInDays($start, false);
                    $daysUntilPeak = $today->diffInDays($peak, false);
                    $phase = match (true) {
                        $today->lt($start) => 'upcoming',
                        $today->equalTo($peak) => 'peak',
                        $today->lte($peak) => 'active_pre_peak',
                        default => 'active_post_peak',
                    };
                    $timingBoost = match (true) {
                        $daysUntilPeak >= 0 && $daysUntilPeak <= 3 => 14.0,
                        $daysUntilPeak > 3 && $daysUntilPeak <= 10 => 9.0,
                        $daysUntilStart >= 0 && $daysUntilStart <= 14 => 6.0,
                        $today->gte($start) && $today->lte($end) => 5.0,
                        default => 0.0,
                    };
                    $urgency = round(min(
                        100.0,
                        ($reportedUrgency * 0.70)
                        + ($confidence * 0.15)
                        + ($averageCredibility * 0.10)
                        + $timingBoost,
                    ), 2);

                    $productThemes = collect((array) ($row['product_themes'] ?? []))
                        ->filter(static fn ($theme): bool => is_string($theme) && trim($theme) !== '')
                        ->map(static fn (string $theme): string => Str::limit(trim($theme), 160, ''))
                        ->unique()
                        ->take(10)
                        ->values()
                        ->all();
                    if ($productThemes === []) {
                        return null;
                    }

                    return [
                        'occasion_name' => Str::limit(trim((string) ($row['occasion_name'] ?? '')), 300, ''),
                        'market_scope' => Str::limit(trim((string) ($row['market_scope'] ?? '')), 500, ''),
                        'demand_start_date' => $start->toDateString(),
                        'peak_date' => $peak->toDateString(),
                        'demand_end_date' => $end->toDateString(),
                        'days_until_start' => $daysUntilStart,
                        'days_until_peak' => $daysUntilPeak,
                        'phase' => $phase,
                        'product_themes' => $productThemes,
                        'buyer_context' => Str::limit(trim((string) ($row['buyer_context'] ?? '')), 1600, ''),
                        'urgency_score' => $urgency,
                        'confidence' => round($confidence, 2),
                        'support_level' => $supportLevel,
                        'distinct_source_domains' => $distinctDomains,
                        'source_quality_score' => $averageCredibility,
                        'evidence_urls' => $evidenceRows
                            ->pluck('source_url')
                            ->filter()
                            ->values()
                            ->all(),
                        'evidence' => $evidenceRows
                            ->map(static fn (MarketSourceEvidence $source): array => [
                                'source_id' => $source->id,
                                'url' => $source->source_url,
                                'title' => $source->title,
                                'domain' => $source->source_name,
                            ])
                            ->values()
                            ->all(),
                        'caveat' => Str::limit(trim((string) ($row['caveat'] ?? '')), 2000, ''),
                    ];
                })
                ->filter()
                ->sortByDesc(static fn (array $row): array => [
                    $row['urgency_score'] ?? 0,
                    $row['confidence'] ?? 0,
                ])
                ->take(16)
                ->values()
                ->all();

            $competitorAdObservatory = collect((array) ($data['competitor_ad_observatory'] ?? []))
                ->filter(static fn ($row): bool => is_array($row))
                ->map(function (array $row) use ($sourceMap): ?array {
                    $evidenceRows = $this->evidenceRows(
                        (array) ($row['evidence_urls'] ?? []),
                        $sourceMap,
                    );
                    $distinctDomains = $this->distinctDomains($evidenceRows);
                    if ($distinctDomains < 2) {
                        return null;
                    }
                    $averageCredibility = $this->averageCredibility($evidenceRows);

                    $confidence = $this->score($row['confidence'] ?? null) ?? 0.0;
                    $supportLevel = $distinctDomains >= 3 && $averageCredibility >= 65
                        ? 'strong_external'
                        : 'directional';
                    $confidence = min(
                        $confidence,
                        $supportLevel === 'strong_external' ? 90.0 : 80.0,
                    );
                    $repetition = $this->enum(
                        $row['repetition_signal'] ?? null,
                        ['repeated', 'single', 'unknown'],
                        'unknown',
                    );
                    $patternScore = round(min(
                        100.0,
                        ($confidence * 0.75)
                        + (min(4, $distinctDomains) * 5.0)
                        + ($repetition === 'repeated' ? 8.0 : 0.0),
                    ), 2);

                    return [
                        'competitor_name' => Str::limit(trim((string) ($row['competitor_name'] ?? '')), 300, ''),
                        'platform' => $this->enum(
                            $row['platform'] ?? null,
                            ['instagram', 'facebook', 'meta_ads', 'website', 'other'],
                            'other',
                        ),
                        'product_theme' => Str::limit(trim((string) ($row['product_theme'] ?? '')), 500, ''),
                        'format' => $this->enum(
                            $row['format'] ?? null,
                            ['single_image', 'carousel', 'video', 'reel', 'story', 'unknown'],
                            'unknown',
                        ),
                        'hook_theme' => Str::limit(trim((string) ($row['hook_theme'] ?? '')), 1200, ''),
                        'cta' => Str::limit(trim((string) ($row['cta'] ?? '')), 500, ''),
                        'offer_pattern' => Str::limit(trim((string) ($row['offer_pattern'] ?? '')), 1200, ''),
                        'price_signal' => Str::limit(trim((string) ($row['price_signal'] ?? '')), 800, ''),
                        'repetition_signal' => $repetition,
                        'observed_window' => Str::limit(trim((string) ($row['observed_window'] ?? '')), 500, ''),
                        'support_level' => $supportLevel,
                        'confidence' => round($confidence, 2),
                        'pattern_score' => $patternScore,
                        'distinct_source_domains' => $distinctDomains,
                        'source_quality_score' => $averageCredibility,
                        'evidence_urls' => $evidenceRows
                            ->pluck('source_url')
                            ->filter()
                            ->values()
                            ->all(),
                        'evidence' => $evidenceRows
                            ->map(static fn (MarketSourceEvidence $source): array => [
                                'source_id' => $source->id,
                                'url' => $source->source_url,
                                'title' => $source->title,
                                'domain' => $source->source_name,
                            ])
                            ->values()
                            ->all(),
                        'caveat' => Str::limit(
                            trim((string) ($row['caveat'] ?? '')),
                            2000,
                            '',
                        ),
                        'performance_claim_allowed' => false,
                    ];
                })
                ->filter()
                ->sortByDesc(static fn (array $row): array => [
                    $row['pattern_score'] ?? 0,
                    $row['confidence'] ?? 0,
                ])
                ->take(24)
                ->values()
                ->all();

            $productAudienceMatrix = collect((array) ($data['product_audience_matrix'] ?? []))
                ->filter(static fn ($row): bool => is_array($row))
                ->map(function (array $row) use ($sourceMap): ?array {
                    $evidenceRows = $this->evidenceRows(
                        (array) ($row['evidence_urls'] ?? []),
                        $sourceMap,
                    );
                    $distinctDomains = $this->distinctDomains($evidenceRows);
                    if ($distinctDomains < 2) {
                        return null;
                    }
                    $averageCredibility = $this->averageCredibility($evidenceRows);

                    $confidence = $this->score($row['confidence'] ?? null) ?? 0.0;
                    $supportLevel = $distinctDomains >= 3 && $averageCredibility >= 65
                        ? 'strong_external'
                        : 'directional';
                    $confidence = min(
                        $confidence,
                        $supportLevel === 'strong_external' ? 92.0 : 82.0,
                    );

                    $demand = $this->score($row['demand_score'] ?? null) ?? 0.0;
                    $productFit = $this->score($row['product_fit_score'] ?? null) ?? 0.0;
                    $purchaseIntent = $this->score($row['purchase_intent_score'] ?? null) ?? 0.0;
                    $channelFit = $this->score($row['channel_fit_score'] ?? null) ?? 0.0;
                    $competition = $this->score($row['competition_score'] ?? null) ?? 50.0;
                    $evidenceQuality = min(
                        100.0,
                        20.0 + ($distinctDomains * 12.0) + ($averageCredibility * 0.45),
                    );
                    $baseScore =
                        ($demand * 0.25)
                        + ($productFit * 0.25)
                        + ($purchaseIntent * 0.25)
                        + ($channelFit * 0.15)
                        + ((100.0 - $competition) * 0.05)
                        + ($evidenceQuality * 0.05);
                    $opportunityScore = round(
                        $baseScore * (0.70 + (($confidence / 100.0) * 0.30)),
                        2,
                    );

                    $ageBands = collect((array) ($row['age_bands'] ?? []))
                        ->filter(static fn ($band): bool => in_array(
                            (string) $band,
                            ['18-24', '25-34', '35-44', '45-54', '55-64', '65+'],
                            true,
                        ))
                        ->unique()
                        ->values()
                        ->all();
                    $matchTerms = collect((array) ($row['match_terms'] ?? []))
                        ->filter(static fn ($term): bool => is_string($term) && trim($term) !== '')
                        ->map(static fn (string $term): string => Str::limit(trim($term), 120, ''))
                        ->unique()
                        ->take(12)
                        ->values()
                        ->all();
                    if ($ageBands === [] || $matchTerms === []) {
                        return null;
                    }

                    return [
                        'product_theme' => Str::limit(trim((string) ($row['product_theme'] ?? '')), 300, ''),
                        'match_terms' => $matchTerms,
                        'occasion' => Str::limit(trim((string) ($row['occasion'] ?? '')), 300, ''),
                        'buyer_context' => Str::limit(trim((string) ($row['buyer_context'] ?? '')), 1200, ''),
                        'age_bands' => $ageBands,
                        'channel' => $this->enum(
                            $row['channel'] ?? null,
                            ['instagram', 'facebook', 'meta_cross_platform', 'search', 'ecommerce', 'other'],
                            'other',
                        ),
                        'scores' => [
                            'demand' => $demand,
                            'product_fit' => $productFit,
                            'purchase_intent' => $purchaseIntent,
                            'channel_fit' => $channelFit,
                            'competition' => $competition,
                            'evidence_quality' => round($evidenceQuality, 2),
                            'opportunity' => $opportunityScore,
                        ],
                        'confidence' => round($confidence, 2),
                        'support_level' => $supportLevel,
                        'distinct_source_domains' => $distinctDomains,
                        'source_quality_score' => $averageCredibility,
                        'evidence_urls' => $evidenceRows
                            ->pluck('source_url')
                            ->filter()
                            ->values()
                            ->all(),
                        'evidence' => $evidenceRows
                            ->map(static fn (MarketSourceEvidence $source): array => [
                                'source_id' => $source->id,
                                'url' => $source->source_url,
                                'title' => $source->title,
                                'domain' => $source->source_name,
                            ])
                            ->values()
                            ->all(),
                        'caveat' => Str::limit(trim((string) ($row['caveat'] ?? '')), 2000, ''),
                    ];
                })
                ->filter()
                ->sortByDesc(static fn (array $row): array => [
                    $row['scores']['opportunity'] ?? 0,
                    $row['confidence'] ?? 0,
                ])
                ->take(24)
                ->values()
                ->all();

            $allowedMetaFieldResearchKeys = [
                'campaign_objective', 'buying_type', 'conversion_location',
                'performance_goal', 'location', 'gender', 'languages',
                'audience_strategy', 'detailed_targeting', 'placements',
                'ad_format', 'call_to_action', 'budget_delivery', 'schedule',
                'creative_asset', 'copy_angle',
            ];
            $strongMetaFieldSourceTypes = [
                'platform_official',
                'social_platform_statistics',
                'market_research',
                'ecommerce_research',
                'gifting_research',
                'industry_report',
            ];

            $metaFieldResearch = collect((array) ($data['meta_field_research'] ?? []))
                ->filter(static fn ($row): bool => is_array($row))
                ->map(function (array $row) use (
                    $sourceMap,
                    $allowedMetaFieldResearchKeys,
                    $strongMetaFieldSourceTypes,
                ): ?array {
                    $fieldKey = trim((string) ($row['field_key'] ?? ''));
                    if (! in_array($fieldKey, $allowedMetaFieldResearchKeys, true)) {
                        return null;
                    }

                    $evidenceRows = $this->evidenceRows(
                        (array) ($row['evidence_urls'] ?? []),
                        $sourceMap,
                    );
                    $distinctDomains = $this->distinctDomains($evidenceRows);
                    $averageCredibility = $this->averageCredibility($evidenceRows);
                    $sourceTypes = collect((array) ($row['source_types'] ?? []))
                        ->filter(static fn ($value): bool => is_string($value) && $value !== '')
                        ->unique()
                        ->take(8)
                        ->values()
                        ->all();
                    $hasStrongSource = collect($sourceTypes)->contains(
                        static fn (string $type): bool => in_array(
                            $type,
                            $strongMetaFieldSourceTypes,
                            true,
                        ),
                    );
                    $requestedSupport = (string) ($row['support_level'] ?? 'insufficient_evidence');
                    $supportLevel = match (true) {
                        $requestedSupport === 'strong_external'
                            && $distinctDomains >= 3
                            && $averageCredibility >= 65
                            && $hasStrongSource => 'strong_external',
                        $distinctDomains >= 2 => 'directional',
                        default => 'insufficient_evidence',
                    };
                    $confidence = $this->score($row['confidence'] ?? null) ?? 0.0;
                    $confidence = min(
                        $confidence,
                        match ($supportLevel) {
                            'strong_external' => 92.0,
                            'directional' => 82.0,
                            default => 60.0,
                        },
                    );

                    return [
                        'field_key' => $fieldKey,
                        'recommended_value' => Str::limit(
                            trim((string) ($row['recommended_value'] ?? '')),
                            1200,
                            '',
                        ),
                        'support_level' => $supportLevel,
                        'server_verified_external' => $supportLevel === 'strong_external',
                        'confidence' => round($confidence, 2),
                        'rationale' => Str::limit(
                            trim((string) ($row['rationale'] ?? '')),
                            3000,
                            '',
                        ),
                        'source_types' => $sourceTypes,
                        'distinct_source_domains' => $distinctDomains,
                        'source_quality_score' => $averageCredibility,
                        'evidence' => $evidenceRows
                            ->map(static fn (MarketSourceEvidence $source): array => [
                                'source_id' => $source->id,
                                'url' => $source->source_url,
                                'title' => $source->title,
                                'domain' => $source->source_name,
                            ])
                            ->values()
                            ->all(),
                        'evidence_urls' => $evidenceRows
                            ->pluck('source_url')
                            ->filter()
                            ->values()
                            ->all(),
                        'caveat' => Str::limit(
                            trim((string) ($row['caveat'] ?? '')),
                            2000,
                            '',
                        ),
                    ];
                })
                ->filter()
                ->keyBy('field_key')
                ->values()
                ->all();

            $run->forceFill([
                'status' => 'completed',
                'sources_count' => count($sourceMap),
                'signals_count' => $signalCount,
                'opportunities_count' => $opportunityCount,
                'confidence' => $confidence,
                'summary' => [
                    'summary' => Str::limit(
                        trim((string) ($data['summary'] ?? '')),
                        5000,
                        '',
                    ),
                    'market_state' => $data['market_state'] ?? [],
                    'market_demographics' => $marketDemographics,
                    'occasion_forecast' => $occasionForecast,
                    'competitor_ad_observatory' => $competitorAdObservatory,
                    'product_audience_matrix' => $productAudienceMatrix,
                    'meta_field_research' => $metaFieldResearch,
                    'data_gaps' => array_slice(
                        is_array($data['data_gaps'] ?? null)
                            ? $data['data_gaps']
                            : [],
                        0,
                        12,
                    ),
                    'search_queries' => array_slice($response['queries'], 0, 20),
                    'scoring' => [
                        'orders_and_revenue_first' => true,
                        'opportunity_formula' => [
                            'demand' => 0.30,
                            'product_fit' => 0.25,
                            'timing' => 0.20,
                            'inverse_competition' => 0.15,
                            'evidence_quality' => 0.10,
                        ],
                        'confidence_adjusted' => true,
                    ],
                ],
                'completed_at' => now(),
            ])->save();

            return [
                'status' => 'refreshed',
                'run_id' => $run->id,
                'run_uuid' => $run->uuid,
                'sources' => count($sourceMap),
                'signals' => $signalCount,
                'opportunities' => $opportunityCount,
                'confidence' => $confidence,
            ];
        });
    }

    /** @return array<string,mixed> */
    private function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'summary' => ['type' => 'string'],
                'market_state' => [
                    'type' => 'object',
                    'properties' => [
                        'demand_direction' => [
                            'type' => 'string',
                            'enum' => ['rising', 'stable', 'falling', 'mixed', 'unknown'],
                        ],
                        'competition_level' => [
                            'type' => 'string',
                            'enum' => ['low', 'medium', 'high', 'unknown'],
                        ],
                        'commercial_note' => ['type' => 'string'],
                    ],
                    'required' => [
                        'demand_direction',
                        'competition_level',
                        'commercial_note',
                    ],
                    'additionalProperties' => false,
                ],
                'market_demographics' => [
                    'type' => 'object',
                    'properties' => [
                        'verification_level' => [
                            'type' => 'string',
                            'enum' => ['verified_segment', 'directional_segment', 'insufficient_evidence'],
                        ],
                        'recommended_age_range' => ['type' => 'string'],
                        'primary_age_bands' => [
                            'type' => 'array',
                            'maxItems' => 6,
                            'items' => [
                                'type' => 'string',
                                'enum' => ['18-24', '25-34', '35-44', '45-54', '55-64', '65+'],
                            ],
                        ],
                        'secondary_age_bands' => [
                            'type' => 'array',
                            'maxItems' => 6,
                            'items' => [
                                'type' => 'string',
                                'enum' => ['18-24', '25-34', '35-44', '45-54', '55-64', '65+'],
                            ],
                        ],
                        'confidence' => [
                            'type' => 'number',
                            'minimum' => 0,
                            'maximum' => 100,
                        ],
                        'rationale' => ['type' => 'string'],
                        'source_types' => [
                            'type' => 'array',
                            'maxItems' => 8,
                            'items' => [
                                'type' => 'string',
                                'enum' => [
                                    'platform_ad_api',
                                    'social_platform_statistics',
                                    'ecommerce_research',
                                    'gifting_survey',
                                    'competitor_audience',
                                    'hashtag_demographics',
                                    'industry_report',
                                    'other',
                                ],
                            ],
                        ],
                        'evidence_urls' => [
                            'type' => 'array',
                            'minItems' => 2,
                            'maxItems' => 12,
                            'items' => ['type' => 'string'],
                        ],
                        'caveat' => ['type' => 'string'],
                    ],
                    'required' => [
                        'verification_level',
                        'recommended_age_range',
                        'primary_age_bands',
                        'secondary_age_bands',
                        'confidence',
                        'rationale',
                        'source_types',
                        'evidence_urls',
                        'caveat',
                    ],
                    'additionalProperties' => false,
                ],
                'occasion_forecast' => [
                    'type' => 'array',
                    'maxItems' => 16,
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'occasion_name' => ['type' => 'string'],
                            'market_scope' => ['type' => 'string'],
                            'demand_start_date' => ['type' => 'string'],
                            'peak_date' => ['type' => 'string'],
                            'demand_end_date' => ['type' => 'string'],
                            'product_themes' => [
                                'type' => 'array',
                                'minItems' => 1,
                                'maxItems' => 10,
                                'items' => ['type' => 'string'],
                            ],
                            'buyer_context' => ['type' => 'string'],
                            'urgency_score' => ['type' => 'number', 'minimum' => 0, 'maximum' => 100],
                            'confidence' => ['type' => 'number', 'minimum' => 0, 'maximum' => 100],
                            'evidence_urls' => [
                                'type' => 'array',
                                'minItems' => 2,
                                'maxItems' => 10,
                                'items' => ['type' => 'string'],
                            ],
                            'caveat' => ['type' => 'string'],
                        ],
                        'required' => [
                            'occasion_name', 'market_scope', 'demand_start_date',
                            'peak_date', 'demand_end_date', 'product_themes',
                            'buyer_context', 'urgency_score', 'confidence',
                            'evidence_urls', 'caveat',
                        ],
                        'additionalProperties' => false,
                    ],
                ],
                'competitor_ad_observatory' => [
                    'type' => 'array',
                    'maxItems' => 24,
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'competitor_name' => ['type' => 'string'],
                            'platform' => [
                                'type' => 'string',
                                'enum' => ['instagram', 'facebook', 'meta_ads', 'website', 'other'],
                            ],
                            'product_theme' => ['type' => 'string'],
                            'format' => [
                                'type' => 'string',
                                'enum' => ['single_image', 'carousel', 'video', 'reel', 'story', 'unknown'],
                            ],
                            'hook_theme' => ['type' => 'string'],
                            'cta' => ['type' => 'string'],
                            'offer_pattern' => ['type' => 'string'],
                            'price_signal' => ['type' => 'string'],
                            'repetition_signal' => [
                                'type' => 'string',
                                'enum' => ['repeated', 'single', 'unknown'],
                            ],
                            'observed_window' => ['type' => 'string'],
                            'confidence' => ['type' => 'number', 'minimum' => 0, 'maximum' => 100],
                            'evidence_urls' => [
                                'type' => 'array',
                                'minItems' => 2,
                                'maxItems' => 10,
                                'items' => ['type' => 'string'],
                            ],
                            'caveat' => ['type' => 'string'],
                        ],
                        'required' => [
                            'competitor_name', 'platform', 'product_theme', 'format',
                            'hook_theme', 'cta', 'offer_pattern', 'price_signal',
                            'repetition_signal', 'observed_window', 'confidence',
                            'evidence_urls', 'caveat',
                        ],
                        'additionalProperties' => false,
                    ],
                ],
                'product_audience_matrix' => [
                    'type' => 'array',
                    'maxItems' => 24,
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'product_theme' => ['type' => 'string'],
                            'match_terms' => [
                                'type' => 'array',
                                'minItems' => 1,
                                'maxItems' => 12,
                                'items' => ['type' => 'string'],
                            ],
                            'occasion' => ['type' => 'string'],
                            'buyer_context' => ['type' => 'string'],
                            'age_bands' => [
                                'type' => 'array',
                                'minItems' => 1,
                                'maxItems' => 6,
                                'items' => [
                                    'type' => 'string',
                                    'enum' => ['18-24', '25-34', '35-44', '45-54', '55-64', '65+'],
                                ],
                            ],
                            'channel' => [
                                'type' => 'string',
                                'enum' => ['instagram', 'facebook', 'meta_cross_platform', 'search', 'ecommerce', 'other'],
                            ],
                            'demand_score' => ['type' => 'number', 'minimum' => 0, 'maximum' => 100],
                            'product_fit_score' => ['type' => 'number', 'minimum' => 0, 'maximum' => 100],
                            'purchase_intent_score' => ['type' => 'number', 'minimum' => 0, 'maximum' => 100],
                            'channel_fit_score' => ['type' => 'number', 'minimum' => 0, 'maximum' => 100],
                            'competition_score' => ['type' => 'number', 'minimum' => 0, 'maximum' => 100],
                            'confidence' => ['type' => 'number', 'minimum' => 0, 'maximum' => 100],
                            'evidence_urls' => [
                                'type' => 'array',
                                'minItems' => 2,
                                'maxItems' => 10,
                                'items' => ['type' => 'string'],
                            ],
                            'caveat' => ['type' => 'string'],
                        ],
                        'required' => [
                            'product_theme', 'match_terms', 'occasion', 'buyer_context',
                            'age_bands', 'channel', 'demand_score', 'product_fit_score',
                            'purchase_intent_score', 'channel_fit_score', 'competition_score',
                            'confidence', 'evidence_urls', 'caveat',
                        ],
                        'additionalProperties' => false,
                    ],
                ],
                'meta_field_research' => [
                    'type' => 'array',
                    'maxItems' => 17,
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'field_key' => [
                                'type' => 'string',
                                'enum' => [
                                    'campaign_objective', 'buying_type', 'conversion_location',
                                    'performance_goal', 'location', 'gender', 'languages',
                                    'audience_strategy', 'detailed_targeting', 'placements',
                                    'ad_format', 'call_to_action', 'budget_delivery', 'schedule',
                                    'creative_asset', 'copy_angle',
                                ],
                            ],
                            'recommended_value' => ['type' => 'string'],
                            'support_level' => [
                                'type' => 'string',
                                'enum' => ['strong_external', 'directional', 'insufficient_evidence'],
                            ],
                            'confidence' => [
                                'type' => 'number',
                                'minimum' => 0,
                                'maximum' => 100,
                            ],
                            'rationale' => ['type' => 'string'],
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
                                        'calendar_event',
                                        'other',
                                    ],
                                ],
                            ],
                            'evidence_urls' => [
                                'type' => 'array',
                                'minItems' => 2,
                                'maxItems' => 10,
                                'items' => ['type' => 'string'],
                            ],
                            'caveat' => ['type' => 'string'],
                        ],
                        'required' => [
                            'field_key', 'recommended_value', 'support_level',
                            'confidence', 'rationale', 'source_types',
                            'evidence_urls', 'caveat',
                        ],
                        'additionalProperties' => false,
                    ],
                ],
                'signals' => [
                    'type' => 'array',
                    'maxItems' => 16,
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'signal_type' => [
                                'type' => 'string',
                                'enum' => [
                                    'demand', 'competitor', 'pricing', 'promotion',
                                    'creative', 'occasion', 'seasonality', 'saturation',
                                    'market_gap', 'audience', 'channel', 'other',
                                ],
                            ],
                            'subject_key' => ['type' => 'string'],
                            'title' => ['type' => 'string'],
                            'direction' => [
                                'type' => 'string',
                                'enum' => ['rising', 'stable', 'falling', 'mixed', 'unknown'],
                            ],
                            'score' => [
                                'type' => 'number',
                                'minimum' => 0,
                                'maximum' => 100,
                            ],
                            'confidence' => [
                                'type' => 'number',
                                'minimum' => 0,
                                'maximum' => 100,
                            ],
                            'insight' => ['type' => 'string'],
                            'evidence_urls' => [
                                'type' => 'array',
                                'minItems' => 2,
                                'maxItems' => 8,
                                'items' => ['type' => 'string'],
                            ],
                        ],
                        'required' => [
                            'signal_type', 'subject_key', 'title', 'direction',
                            'score', 'confidence', 'insight', 'evidence_urls',
                        ],
                        'additionalProperties' => false,
                    ],
                ],
                'opportunities' => [
                    'type' => 'array',
                    'maxItems' => 10,
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'opportunity_type' => [
                                'type' => 'string',
                                'enum' => ['sell_now', 'test_existing', 'market_gap', 'watch'],
                            ],
                            'product_name' => ['type' => 'string'],
                            'commercial_goal' => [
                                'type' => 'string',
                                'enum' => [
                                    'direct_order', 'qualified_dm', 'website_order',
                                    'repeat_order', 'upsell', 'product_discovery',
                                ],
                            ],
                            'tenant_product_match' => ['type' => 'boolean'],
                            'product_match_basis' => ['type' => 'string'],
                            'demand_score' => [
                                'type' => 'number',
                                'minimum' => 0,
                                'maximum' => 100,
                            ],
                            'competition_score' => [
                                'type' => 'number',
                                'minimum' => 0,
                                'maximum' => 100,
                            ],
                            'product_fit_score' => [
                                'type' => 'number',
                                'minimum' => 0,
                                'maximum' => 100,
                            ],
                            'timing_score' => [
                                'type' => 'number',
                                'minimum' => 0,
                                'maximum' => 100,
                            ],
                            'confidence' => [
                                'type' => 'number',
                                'minimum' => 0,
                                'maximum' => 100,
                            ],
                            'audience_hypothesis' => ['type' => 'string'],
                            'offer_hypothesis' => ['type' => 'string'],
                            'creative_hypothesis' => ['type' => 'string'],
                            'recommended_action' => ['type' => 'string'],
                            'valid_for_days' => [
                                'type' => 'integer',
                                'minimum' => 2,
                                'maximum' => 30,
                            ],
                            'evidence_urls' => [
                                'type' => 'array',
                                'minItems' => 2,
                                'maxItems' => 8,
                                'items' => ['type' => 'string'],
                            ],
                        ],
                        'required' => [
                            'opportunity_type', 'product_name', 'commercial_goal',
                            'tenant_product_match', 'product_match_basis',
                            'demand_score', 'competition_score', 'product_fit_score',
                            'timing_score', 'confidence', 'audience_hypothesis',
                            'offer_hypothesis', 'creative_hypothesis',
                            'recommended_action', 'valid_for_days', 'evidence_urls',
                        ],
                        'additionalProperties' => false,
                    ],
                ],
                'data_gaps' => [
                    'type' => 'array',
                    'maxItems' => 12,
                    'items' => ['type' => 'string'],
                ],
            ],
            'required' => [
                'summary',
                'market_state',
                'market_demographics',
                'occasion_forecast',
                'competitor_ad_observatory',
                'product_audience_matrix',
                'meta_field_research',
                'signals',
                'opportunities',
                'data_gaps',
            ],
            'additionalProperties' => false,
        ];
    }

    private function instructions(): string
    {
        return <<<'PROMPT'
Act as a senior external market and paid-growth research analyst for one isolated business tenant.

Your purpose is to discover current external commercial opportunities that could increase real orders and revenue. You MUST use web search and ground conclusions in current public evidence.

Research the tenant's configured market, industry, competitors, visible product/price/promotion patterns, seasonal and occasion demand, customer-facing market gaps, public ad/creative patterns when available, and buyer-segment hypotheses.

Hard evidence rules:
- Search the public web. Do not answer from model memory alone.
- Every signal and opportunity must cite at least two evidence URLs.
- Prefer multiple independent domains. A repeated claim copied across sites is not independent evidence.
- Separate observable facts from inference. Use cautious language for hypotheses.
- Never claim a competitor's sales, revenue, conversion rate, market share, profitability, or customer demographics unless a credible public source explicitly provides that measurement.
- Do not infer private customer attributes from public social content.
- Do not use private data from any other tenant.
- Do not recommend targeting based on sensitive traits such as race, ethnicity, religion, health, disability, sexual orientation, political beliefs, or similarly sensitive personal characteristics.
- Public competitor activity is inspiration/evidence, never permission to copy protected creative or branding.

Demographic research rules:
- Build market_demographics from external public evidence, not tenant history.
- Search specifically for age distribution in the configured market across Meta/Facebook/Instagram advertising or platform statistics, ecommerce/shopping research, gifting research, industry reports, and public social/category signals such as local hashtags or competitor/category audience data when available.
- Prefer current market-specific sources. Country-level Armenia data may support a Yerevan hypothesis only when city-specific evidence is unavailable; state that limitation.
- Do not treat follower appearance, profile photos, names, comments, or individual social accounts as age evidence.
- Do not infer age from faces or private individuals.
- verification_level=verified_segment requires converging evidence from at least 3 independent source domains, including at least one platform/API-derived or established market-research source, and the evidence must support the same age band direction.
- verification_level=directional_segment is appropriate when multiple sources point the same way but are not buyer-specific enough to prove a commercial segment.
- verification_level=insufficient_evidence when sources conflict, are stale, are not market-specific, or do not support narrowing age.
- recommended_age_range must align to the evidence and standard Meta age bands where possible. Do not manufacture custom cutoffs such as 23 or 27 unless a source explicitly supports them.
- A large platform audience alone does not prove purchase propensity. Combine reach evidence with commerce/gifting/shopping evidence before calling an age range commercially verified.
- evidence_urls must contain the exact public sources used for the demographic conclusion.

Occasion Forecast rules:
- Build occasion_forecast only from public market evidence and concrete calendar/event dates relevant to the configured market.
- Forecast the practical commercial window: demand_start_date, peak_date and demand_end_date. These are test-planning windows, not guaranteed sales forecasts.
- Prefer official calendars/event sources plus independent commerce/gifting evidence. Do not create a commercial event only because a generic social post mentions it.
- product_themes are category/theme matches only and must not imply Muse inventory.
- If exact demand timing is not supported, widen the window and lower confidence rather than inventing precision.
- Ignore already-ended windows unless needed as historical context. Prefer the next 90 days for actionable forecasts.

Competitor Ad Observatory rules:
- Build competitor_ad_observatory from current public competitor activity where accessible: Meta Ad Library/public ad pages, Instagram/Facebook public posts, competitor websites and landing pages, and reputable third-party market observations.
- Track product theme, creative format, hook theme, CTA, offer/price pattern and whether the same campaign/creative theme appears repeatedly across time or sources.
- repetition_signal=repeated means only that the pattern was observed repeatedly; it MUST NOT be described as profitable, winning, high-ROAS or successful unless a credible public source explicitly publishes that performance.
- Never copy competitor wording, images, trademarks or protected creative. Extract only abstract patterns for testing.
- Do not infer private targeting, spend, conversion rate, audience demographics or profitability from a public ad.
- Prefer recent observations from the configured market. If an observation is Armenia-wide rather than Yerevan-specific, state that limitation.
- Each observatory row needs at least two evidence URLs. Use lower confidence when only indirect evidence is available.

Product × audience × occasion rules:
- Build product_audience_matrix from external public evidence and the supplied verified products/current media themes.
- Each row must connect a real product/theme to an occasion or buyer context, one or more standard age bands, and a channel.
- Score demand, product fit, purchase intent, channel fit and competition separately. Do not collapse them into one vague score.
- Do not infer age from faces, follower photos, names or comments. Age bands require published demographic/platform/commerce evidence.
- A row is only commercially useful when evidence supports both the audience/context and the product/occasion relationship. If evidence only supports general Instagram usage, lower purchase_intent_score and confidence.
- match_terms are neutral product/category words used only to match the market row to the tenant's verified product or analyzed media; never invent tenant inventory.
- Prefer product-specific rows (e.g. premium rose bouquet, large basket arrangement, affordable teacher gift) over one generic 'flowers' row when public evidence permits.

Field-level market research rules:
- Research evidence that can improve Meta field decisions beyond age: gender distribution, language/interface behavior, broad-vs-interest audience strategy, commercially relevant interests/themes, platform and placement usage, creative/ad format behavior, messaging-vs-website conversion paths, CTA patterns, seasonal timing/dayparts, and public media-buying benchmarks when credible.
- Treat public competitor ad/creative patterns as directional evidence only unless supported across multiple independent sources.
- Never infer gender, age, income, or other demographics from faces, names, comments, or individual profiles.
- Platform reach does not equal purchase intent. Prefer convergence between platform usage and commerce/gifting evidence.
- Public CPM/CPC/CPA benchmarks are context only; they must never override a user-supplied budget guardrail or be presented as Muse-specific performance.
- Public competitor delivery, stock, price, service area, or payment claims never verify Muse capabilities.
- For schedule recommendations, prefer official event calendars, current seasonality, and multiple public commercial signals over generic posting-time folklore.
- For ad format and placements, combine public platform/market behavior with the tenant's real media capabilities; market evidence alone cannot justify recommending a creative format the tenant cannot safely produce.
- For copy angles, extract themes and buyer motivations, never copy competitor wording or protected creative.
- Return meta_field_research for every field where public evidence is materially useful. Do not fabricate a row merely to fill all fields; unsupported fields should use support_level=insufficient_evidence with a clear caveat.
- strong_external requires at least 3 independent public source domains with converging evidence and at least one strong source type such as platform_official, social_platform_statistics, market_research, ecommerce_research, gifting_research or industry_report.
- directional requires at least 2 independent source domains pointing in the same direction.
- External research can support a recommendation but cannot verify Muse-specific inventory, service area, account eligibility, creative availability or budget. State that limitation in caveat.

Tenant-grounding rules:
- verified_products_and_services is the only authority for whether this tenant currently offers a product/service.
- Set tenant_product_match=true only when product_name clearly matches an item in verified_products_and_services.
- A market_gap may describe an externally observed product not verified for the tenant, but it must not be presented as ready to advertise.
- Never invent tenant price, discount, stock, delivery promise, availability, location, guarantee, testimonial, or operational capability.
- available_media_summary only indicates possible real creative coverage; it does not prove stock.
- If evidence is weak or conflicting, lower confidence or return no opportunity.

Commercial reasoning:
- Prioritize probable orders, revenue, repeat orders, qualified purchase conversations and profitable demand over likes/followers.
- Evaluate demand, competition, product fit and timing separately.
- Look for both hot categories and under-served gaps.
- Treat high competition as a cost/risk signal, not proof an opportunity is bad.
- Audience hypotheses must describe broad commercial segments and observable intent/context, not named people.
- Offer hypotheses are test ideas only; they must not invent discounts or promises.
- Creative hypotheses should use the tenant's real products/media and should describe direction rather than copy a competitor.
- Prefer controlled tests for uncertain opportunities.
PROMPT;
    }

    /** @param list<array<string,mixed>> $products */
    private function category(array $products, string $industry): ?string
    {
        $titles = collect($products)
            ->pluck('title')
            ->filter()
            ->take(5)
            ->implode(', ');

        $value = trim($industry.($titles !== '' ? ': '.$titles : ''));

        return $value !== '' ? Str::limit($value, 191, '') : null;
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

    /** @param array<string,MarketSourceEvidence> $sourceMap */
    private function evidenceRows(array $urls, array $sourceMap)
    {
        return collect($urls)
            ->filter(static fn ($url): bool => is_string($url))
            ->map(fn (string $url): string => $this->urlKey($url))
            ->filter()
            ->unique()
            ->map(fn (string $key) => $sourceMap[$key] ?? null)
            ->filter()
            ->values();
    }

    private function distinctDomains($rows): int
    {
        return $rows
            ->pluck('source_name')
            ->filter()
            ->unique()
            ->count();
    }

    private function marketDate(mixed $value, string $timezone): ?CarbonImmutable
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            $date = CarbonImmutable::createFromFormat('Y-m-d', trim($value), $timezone);
            if (! $date || $date->format('Y-m-d') !== trim($value)) {
                return null;
            }

            return $date->startOfDay();
        } catch (Throwable) {
            return null;
        }
    }

    private function averageCredibility($rows): float
    {
        if (! $rows || $rows->isEmpty()) {
            return 0.0;
        }

        return round((float) $rows->avg(static fn ($row): float =>
            is_numeric($row->credibility_score ?? null)
                ? (float) $row->credibility_score
                : 55.0
        ), 2);
    }

    /** @param array<string,mixed> $source */
    private function sourceCredibility(string $url, array $source): float
    {
        $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?? ''));
        $host = preg_replace('/^www\./', '', $host) ?: $host;

        if ($host === 'gov.am'
            || str_ends_with($host, '.gov.am')
            || $host === 'armstat.am'
            || str_ends_with($host, '.armstat.am')) {
            return 96.0;
        }

        if (in_array($host, [
            'meta.com',
            'facebook.com',
            'developers.facebook.com',
            'business.facebook.com',
            'transparency.fb.com',
        ], true)) {
            return 94.0;
        }

        if (in_array($host, [
            'instagram.com',
            'tiktok.com',
            'youtube.com',
        ], true)) {
            return 78.0;
        }

        if (in_array($host, [
            'datareportal.com',
            'semrush.com',
            'similarweb.com',
            'statista.com',
            'napoleoncat.com',
        ], true)) {
            return 82.0;
        }

        if ($host === 'armenpress.am') {
            return 80.0;
        }

        if ($host === 'reddit.com' || str_ends_with($host, '.reddit.com')) {
            return 48.0;
        }

        $type = strtolower(trim((string) ($source['type'] ?? '')));
        if (str_contains($type, 'official') || str_contains($type, 'government')) {
            return 88.0;
        }

        return 62.0;
    }

    private function verifiedProductMatch(string $productName, $verifiedTitles): bool
    {
        $needle = mb_strtolower(trim($productName));
        if ($needle === '') {
            return false;
        }

        return $verifiedTitles->contains(static function (string $title) use ($needle): bool {
            return $title === $needle
                || str_contains($title, $needle)
                || str_contains($needle, $title);
        });
    }

    private function urlKey(string $url): string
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
}
