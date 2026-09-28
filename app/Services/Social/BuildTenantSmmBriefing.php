<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\BusinessKnowledgeItem;
use App\Models\SocialConversationSignal;
use App\Models\SocialExperiment;
use App\Models\SocialInstagramSalesConversation;
use App\Models\SocialLearningPattern;
use App\Models\SocialMediaItem;
use App\Models\SocialSourceAsset;
use App\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

final class BuildTenantSmmBriefing
{
    public function __construct(
        private readonly RefreshSocialLearningPatterns $learning,
        private readonly BuildTenantAudienceIntelligence $audience,
        private readonly BuildTenantContentFatigue $fatigue,
        private readonly BuildTenantVisualIntelligence $visualIntelligence,
        private readonly BuildTenantReelIntelligence $reelIntelligence,
        private readonly BuildTenantPublicationPerformanceIntelligence $publicationPerformance,
        private readonly BuildTenantSeasonalityIntelligence $seasonality,
        private readonly BuildTenantTrendIntelligence $trendIntelligence,
        private readonly BuildTenantMarketIntelligence $marketIntelligence,
        private readonly BuildTenantScheduleIntelligence $scheduleIntelligence,
        private readonly BuildTenantAgentHealth $agentHealth,
        private readonly BuildSalesAttributionIntelligence $salesAttribution,
        private readonly ResolveTenantSmmCapabilities $capabilities,
    ) {}

    /** @return array<string,mixed> */
    public function build(Tenant $tenant, int $days = 60): array
    {
        $operating = $this->capabilities->resolve($tenant);

        $latestLearning = SocialLearningPattern::query()
            ->where('tenant_id', $tenant->id)
            ->where('platform', 'instagram')
            ->max('refreshed_at');

        if ($latestLearning === null || CarbonImmutable::parse($latestLearning)->lt(now()->subDay())) {
            $this->learning->refresh($tenant);
        }

        $profile = $tenant->businessProfile()->first();
        $knowledge = BusinessKnowledgeItem::query()
            ->where('tenant_id', $tenant->id)
            ->where('active', true)
            ->whereNotNull('verified_at')
            ->orderBy('kind')
            ->orderByDesc('verified_at')
            ->limit(100)
            ->get();

        $connection = $tenant->socialConnections()
            ->where('platform', 'instagram')
            ->where('status', 'active')
            ->first();

        $media = SocialMediaItem::query()
            ->with('latestInsight')
            ->where('tenant_id', $tenant->id)
            ->where('platform', 'instagram')
            ->where('published_at', '>=', now()->subDays(max(1, $days)))
            ->latest('published_at')
            ->limit(120)
            ->get();

        $measured = $media
            ->filter(static fn (SocialMediaItem $item): bool => $item->latestInsight !== null)
            ->values();

        $totalReach = (int) $measured->sum(
            fn (SocialMediaItem $item): int => (int) ($item->latestInsight?->reach ?? 0),
        );

        $patterns = SocialLearningPattern::query()
            ->where('tenant_id', $tenant->id)
            ->where('platform', 'instagram')
            ->orderByRaw("CASE confidence WHEN 'high' THEN 3 WHEN 'medium' THEN 2 ELSE 1 END DESC")
            ->orderByDesc('signal_score')
            ->limit(24)
            ->get();

        $conversationSignals = SocialConversationSignal::query()
            ->where('tenant_id', $tenant->id)
            ->where('classified_at', '>=', now()->subDays(max(7, $days)))
            ->latest('classified_at')
            ->limit(500)
            ->get();

        $salesConversations = SocialInstagramSalesConversation::query()
            ->where('tenant_id', $tenant->id)
            ->where('last_activity_at', '>=', now()->subDays(max(30, $days)))
            ->latest('last_activity_at')
            ->limit(1000)
            ->get();

        $audienceIntelligence = $this->audience->build($tenant, max(60, $days));
        $contentFatigue = $this->fatigue->build($tenant, min(90, max(30, $days)));
        $visualIntelligence = $this->visualIntelligence->build($tenant, max(60, $days));
        $reelIntelligence = ($operating['stages']['reel_intelligence'] ?? false) === true
            ? $this->reelIntelligence->build(
                $tenant,
                (int) config('social.openai.reels.learning_window_days', 120),
            )
            : [
                'enabled' => false,
                'reason' => 'Reel Intelligence is disabled for this tenant.',
            ];
        $publicationPerformanceIntelligence = $this->publicationPerformance->build(
            $tenant,
            max(60, $days),
        );
        $salesAttributionIntelligence = $this->salesAttribution->build(
            $tenant,
            max(90, $days),
        );

        $sourceAssets = SocialSourceAsset::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'active')
            ->where('ai_enabled', true)
            ->latest('id')
            ->limit(200)
            ->get();

        $sourceVideos = $sourceAssets
            ->where('asset_type', 'video')
            ->values();

        $usableReelSources = $sourceVideos
            ->filter(static function (SocialSourceAsset $asset): bool {
                $metadata = is_array($asset->metadata) ? $asset->metadata : [];

                $profile = is_array($metadata['video_profile'] ?? null)
                    ? $metadata['video_profile']
                    : null;

                return (int) ($asset->duration_ms ?? 0) >= 5000
                    && is_array($profile)
                    && (int) ($profile['profile_version'] ?? 1) >= AnalyzeTenantSourceVideo::PROFILE_VERSION;
            })
            ->values();

        $sourceMediaInventory = [
            'active_assets' => $sourceAssets->count(),
            'images' => $sourceAssets->where('asset_type', 'image')->count(),
            'videos' => $sourceVideos->count(),
            'usable_reel_sources' => $usableReelSources->count(),
            'vertical_videos' => $usableReelSources
                ->where('orientation', 'vertical')
                ->count(),
            'analyzed_videos' => $sourceVideos
                ->filter(static function (SocialSourceAsset $asset): bool {
                    $metadata = is_array($asset->metadata) ? $asset->metadata : [];

                    $profile = is_array($metadata['video_profile'] ?? null)
                        ? $metadata['video_profile']
                        : null;

                    return is_array($profile)
                        && (int) ($profile['profile_version'] ?? 1) >= AnalyzeTenantSourceVideo::PROFILE_VERSION;
                })
                ->count(),
            'analyzed_images' => $sourceAssets
                ->where('asset_type', 'image')
                ->filter(static function (SocialSourceAsset $asset): bool {
                    $metadata = is_array($asset->metadata) ? $asset->metadata : [];

                    $profile = is_array($metadata['image_profile'] ?? null)
                        ? $metadata['image_profile']
                        : null;

                    return is_array($profile)
                        && (int) ($profile['profile_version'] ?? 1) >= AnalyzeTenantSourceImage::PROFILE_VERSION;
                })
                ->count(),
            'recent_image_examples' => $sourceAssets
                ->where('asset_type', 'image')
                ->filter(static function (SocialSourceAsset $asset): bool {
                    $metadata = is_array($asset->metadata) ? $asset->metadata : [];

                    $profile = is_array($metadata['image_profile'] ?? null)
                        ? $metadata['image_profile']
                        : null;

                    return is_array($profile)
                        && (int) ($profile['profile_version'] ?? 1) >= AnalyzeTenantSourceImage::PROFILE_VERSION;
                })
                ->take(8)
                ->map(static function (SocialSourceAsset $asset): array {
                    $metadata = is_array($asset->metadata) ? $asset->metadata : [];
                    $profile = is_array($metadata['image_profile'] ?? null)
                        ? $metadata['image_profile']
                        : [];

                    return [
                        'asset_id' => $asset->id,
                        'title' => $asset->title,
                        'alt_text' => $asset->alt_text,
                        'orientation' => $asset->orientation,
                        'subject_category' => $profile['subject_category'] ?? null,
                        'composition' => $profile['composition'] ?? null,
                        'summary' => $profile['summary'] ?? null,
                        'tags' => $profile['tags'] ?? [],
                        'content_opportunities' => $profile['content_opportunities'] ?? [],
                        'suggested_formats' => $profile['suggested_formats'] ?? [],
                        'seasonality' => $profile['seasonality'] ?? null,
                        'seasonal_fit' => $profile['seasonal_fit'] ?? [],
                        'occasion_fit' => $profile['occasion_fit'] ?? [],
                        'seasonal_signals' => $profile['seasonal_signals'] ?? [],
                        'domain_summary' => $profile['domain_summary'] ?? null,
                        'business_entities' => $profile['business_entities'] ?? [],
                        'business_attributes' => $profile['business_attributes'] ?? [],
                        'usage_count' => (int) $asset->usage_count,
                        'last_used_at' => $asset->last_used_at?->toIso8601String(),
                        'profile_confidence' => $profile['confidence'] ?? null,
                    ];
                })
                ->values()
                ->all(),
            'recent_video_examples' => $usableReelSources
                ->take(8)
                ->map(static function (SocialSourceAsset $asset): array {
                    $metadata = is_array($asset->metadata) ? $asset->metadata : [];
                    $profile = is_array($metadata['video_profile'] ?? null)
                        ? $metadata['video_profile']
                        : [];

                    return [
                        'asset_id' => $asset->id,
                        'source_type' => $asset->source_type,
                        'title' => $asset->title,
                        'alt_text' => $asset->alt_text,
                        'duration_seconds' => $asset->duration_ms !== null
                            ? round($asset->duration_ms / 1000, 1)
                            : null,
                        'orientation' => $asset->orientation,
                        'opening_scene_type' => $profile['opening_scene_type'] ?? null,
                        'dominant_scene_type' => $profile['dominant_scene_type'] ?? null,
                        'visual_energy' => $profile['visual_energy'] ?? null,
                        'scene_variety' => $profile['scene_variety'] ?? null,
                        'seasonality' => $profile['seasonality'] ?? null,
                        'seasonal_fit' => $profile['seasonal_fit'] ?? [],
                        'occasion_fit' => $profile['occasion_fit'] ?? [],
                        'seasonal_signals' => $profile['seasonal_signals'] ?? [],
                        'domain_summary' => $profile['domain_summary'] ?? null,
                        'business_entities' => $profile['business_entities'] ?? [],
                        'business_attributes' => $profile['business_attributes'] ?? [],
                        'summary' => $profile['summary'] ?? null,
                        'tags' => $profile['tags'] ?? [],
                        'profile_confidence' => $profile['confidence'] ?? null,
                    ];
                })
                ->values()
                ->all(),
            'rules' => [
                'reel_requires_usable_source_video' => true,
                'story_uses_vertical_9_16_creative' => true,
                'story_video_requires_usable_source_video' => true,
                'source_metadata_is_descriptive_not_factual_authority' => true,
                'prefer_relevant_real_media_before_generation' => true,
                'avoid_recently_reused_source_media' => true,
            ],
        ];

        $generatableContentTypes = $usableReelSources->isNotEmpty()
            ? ['photo', 'carousel', 'story', 'story_video', 'reel']
            : ['photo', 'carousel', 'story'];

        $executionCapabilities = [
            'publishable_content_types' => ['photo', 'carousel', 'story', 'story_video', 'reel'],
            'generatable_content_types' => $generatableContentTypes,
            'recommended_content_types' => $generatableContentTypes,
            'photo_publish_supported' => true,
            'story_publish_supported' => true,
            'story_video_publish_supported' => true,
            'reel_publish_supported' => true,
            'carousel_publish_supported' => true,
            'story_generation_available' => true,
            'story_video_generation_available' => $usableReelSources->isNotEmpty(),
            'reel_generation_available' => $usableReelSources->isNotEmpty(),
            'rule' => 'Only recommend formats that are both currently generatable for this tenant and supported by the downstream publishing pipeline.',
        ];

        $seasonalityIntelligence = $this->seasonality->build($tenant, 365, 3);
        $trendIntelligence = ($operating['stages']['trend_intelligence'] ?? false) === true
            ? $this->trendIntelligence->build($tenant)
            : [
                'enabled' => false,
                'reason' => 'Trend Intelligence is disabled for this tenant.',
            ];
        $marketIntelligence = $this->marketIntelligence->build($tenant);
        $scheduleIntelligence = $this->scheduleIntelligence->build($tenant, max(60, $days));
        $agentHealth = $this->agentHealth->build($tenant, 30);

        $activeExperiment = SocialExperiment::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'running')
            ->with('variants:id,social_experiment_id,key,label,instruction')
            ->latest('id')
            ->first();

        $completedExperiments = SocialExperiment::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'completed')
            ->whereNotNull('result_summary')
            ->latest('completed_at')
            ->limit(8)
            ->get();

        $experimentIntelligence = [
            'active' => $activeExperiment ? [
                'uuid' => $activeExperiment->uuid,
                'dimension' => $activeExperiment->dimension,
                'objective' => $activeExperiment->objective,
                'hypothesis' => $activeExperiment->hypothesis,
                'planner_confidence' => $activeExperiment->planner_confidence,
                'started_at' => $activeExperiment->started_at?->toIso8601String(),
                'variants' => $activeExperiment->variants->map(
                    static fn ($variant): array => [
                        'key' => $variant->key,
                        'label' => $variant->label,
                        'instruction' => $variant->instruction,
                    ],
                )->all(),
            ] : null,
            'recent_results' => $completedExperiments->map(
                static fn (SocialExperiment $experiment): array => [
                    'uuid' => $experiment->uuid,
                    'dimension' => $experiment->dimension,
                    'hypothesis' => $experiment->hypothesis,
                    'planner_confidence' => $experiment->planner_confidence,
                    'result' => $experiment->result_summary ?? [],
                    'completed_at' => $experiment->completed_at?->toIso8601String(),
                ],
            )->values()->all(),
            'rules' => [
                'medium_high_confidence_can_inform_strategy' => true,
                'low_confidence_is_exploratory' => true,
                'single_variable_experiments_only' => true,
            ],
        ];

        if (($operating['stages']['experiments'] ?? false) !== true) {
            $experimentIntelligence = [
                'enabled' => false,
                'reason' => 'Experiment Agent is disabled for this tenant.',
                'active' => null,
                'recent_results' => [],
                'rules' => [
                    'medium_high_confidence_can_inform_strategy' => false,
                    'low_confidence_is_exploratory' => false,
                    'single_variable_experiments_only' => true,
                ],
            ];
        }

        $conversationIntelligence = ($operating['stages']['conversation_intelligence'] ?? false) === true
            ? [
            'total_signals' => $conversationSignals->count(),
            'questions' => $conversationSignals->where('is_question', true)->count(),
            'ready_to_contact' => $conversationSignals
                ->where('planning_stage', 'ready_to_contact')
                ->count(),
            'sales_funnel' => [
                'conversations' => $salesConversations->count(),
                'leads' => $salesConversations->where('status', 'lead')->count(),
                'high_intent' => $salesConversations
                    ->where('status', 'high_intent')
                    ->count(),
                'order_candidates' => $salesConversations
                    ->where('status', 'order_candidate')
                    ->count(),
                'order_placed' => $salesConversations
                    ->where('status', 'order_placed')
                    ->count(),
                'cancelled' => $salesConversations
                    ->where('status', 'cancelled')
                    ->count(),
                'high_confidence_orders' => $salesConversations
                    ->where('status', 'order_placed')
                    ->where('confidence', 'high')
                    ->count(),
                'rules' => [
                    'conversation_level_unique_counts' => true,
                    'raw_messages_excluded' => true,
                    'manual_orders_override_ai' => true,
                ],
            ],
            'top_intents' => $conversationSignals
                ->groupBy('intent')
                ->map(static fn (Collection $group, string $intent): array => [
                    'intent' => $intent,
                    'count' => $group->count(),
                    'comments' => $group->where('source_kind', 'comment')->count(),
                    'dms' => $group->where('source_kind', 'dm')->count(),
                    'questions' => $group->where('is_question', true)->count(),
                    'confidence' => $group->count() >= 10
                        ? 'high'
                        : ($group->count() >= 4 ? 'medium' : 'low'),
                ])
                ->sortByDesc(static fn (array $row): array => [
                    $row['confidence'] === 'high' ? 2 : ($row['confidence'] === 'medium' ? 1 : 0),
                    $row['count'],
                ])
                ->take(12)
                ->values()
                ->all(),
            'top_questions' => $conversationSignals
                ->filter(static fn (SocialConversationSignal $signal): bool =>
                    $signal->is_question
                    && is_string($signal->canonical_question)
                    && trim($signal->canonical_question) !== ''
                )
                ->groupBy(static fn (SocialConversationSignal $signal): string =>
                    mb_strtolower(trim((string) $signal->canonical_question))
                )
                ->map(static function (Collection $group): array {
                    $first = $group->first();

                    return [
                        'question' => $first?->canonical_question,
                        'intent' => $first?->intent,
                        'count' => $group->count(),
                        'confidence' => $group->count() >= 5
                            ? 'high'
                            : ($group->count() >= 2 ? 'medium' : 'low'),
                    ];
                })
                ->sortByDesc('count')
                ->take(10)
                ->values()
                ->all(),
            'privacy' => [
                'raw_messages_in_director_context' => false,
                'sender_identity_in_director_context' => false,
            ],
        ]
            : [
                'enabled' => false,
                'reason' => 'Conversation Intelligence is disabled for this tenant.',
                'total_signals' => 0,
                'questions' => 0,
                'ready_to_contact' => 0,
                'sales_funnel' => [
                    'conversations' => 0,
                    'leads' => 0,
                    'high_intent' => 0,
                    'order_candidates' => 0,
                    'order_placed' => 0,
                    'cancelled' => 0,
                    'high_confidence_orders' => 0,
                    'rules' => [
                        'conversation_level_unique_counts' => true,
                        'raw_messages_excluded' => true,
                        'manual_orders_override_ai' => true,
                    ],
                ],
                'top_intents' => [],
                'top_questions' => [],
                'privacy' => [
                    'raw_messages_in_director_context' => false,
                    'sender_identity_in_director_context' => false,
                ],
            ];

        return [
            'tenant' => [
                'id' => $tenant->id,
                'name' => $tenant->name,
                'timezone' => $tenant->timezone,
            ],
            'tenant_instructions' => [
                'ai_smm' => $profile?->ai_instructions,
                'priority' => 'tenant_configuration',
                'rule' => 'Apply only when compatible with system and agent rules, factual safety, platform policy, and execution constraints.',
            ],
            'business' => [
                'name' => $profile?->business_name,
                'industry' => $profile?->industry,
                'description' => $profile?->description,
                'website' => $profile?->website,
                'phone' => $profile?->phone,
                'city' => $profile?->city,
                'languages' => $profile?->languages ?? [],
                'goals' => $profile?->goals ?? [],
                'brand_tone' => $profile?->brand_tone,
            ],
            'business_knowledge' => $knowledge->map(
                static fn (BusinessKnowledgeItem $item): array => [
                    'kind' => $item->kind,
                    'title' => $item->title,
                    'content' => mb_substr(trim($item->content), 0, 1600),
                    'language' => $item->language,
                    'metadata' => $item->metadata ?? [],
                    'source_type' => $item->source_type,
                    'verified_at' => $item->verified_at?->toIso8601String(),
                ],
            )->values()->all(),
            'instagram' => [
                'connected' => $connection !== null,
                'username' => $connection?->username,
                'account_type' => $connection?->profile_data['account_type'] ?? null,
                'last_synced_at' => $connection?->last_synced_at?->toIso8601String(),
            ],
            'performance' => [
                'window_days' => $days,
                'media_count' => $media->count(),
                'measured_media_count' => $measured->count(),
                'total_reach' => $totalReach,
                'total_views' => (int) $measured->sum(
                    fn (SocialMediaItem $item): int => (int) ($item->latestInsight?->views ?? 0),
                ),
                'total_interactions' => (int) $measured->sum(
                    fn (SocialMediaItem $item): int => (int) ($item->latestInsight?->total_interactions ?? 0),
                ),
                'saved' => (int) $measured->sum(
                    fn (SocialMediaItem $item): int => (int) ($item->latestInsight?->saved ?? 0),
                ),
                'shares' => (int) $measured->sum(
                    fn (SocialMediaItem $item): int => (int) ($item->latestInsight?->shares ?? 0),
                ),
                'learning_ready' => $measured->count() >= 10 && $totalReach >= 500,
                'by_format' => $this->grouped($measured, $tenant, 'format'),
                'by_posting_window' => $this->grouped($measured, $tenant, 'posting_window'),
            ],
            'learning_patterns' => $patterns->map(static fn (SocialLearningPattern $pattern): array => [
                'dimension' => $pattern->dimension,
                'value' => $pattern->value,
                'sample_size' => $pattern->sample_size,
                'total_reach' => $pattern->total_reach,
                'average_reach' => $pattern->average_reach,
                'average_engagement_rate' => $pattern->average_engagement_rate,
                'average_save_rate' => $pattern->average_save_rate,
                'average_share_rate' => $pattern->average_share_rate,
                'signal_score' => $pattern->signal_score,
                'confidence' => $pattern->confidence,
            ])->values()->all(),
            'conversation_intelligence' => $conversationIntelligence,
            'audience_intelligence' => $audienceIntelligence,
            'content_fatigue' => $contentFatigue,
            'visual_intelligence' => $visualIntelligence,
            'reel_intelligence' => $reelIntelligence,
            'publication_performance_intelligence' => $publicationPerformanceIntelligence,
            'sales_attribution' => $salesAttributionIntelligence,
            'source_media_inventory' => $sourceMediaInventory,
            'execution_capabilities' => $executionCapabilities,
            'operating_capabilities' => [
                'mode' => $operating['mode'],
                'approval_mode' => $operating['approval_mode'],
                'human_approval_required' => $operating['human_approval_required'],
                'automatic_approval_allowed' => $operating['automatic_approval_allowed'],
                'approved_publishing_allowed' => $operating['approved_publishing_allowed'],
                'automatic_publishing_allowed' => $operating['automatic_publishing_allowed'],
                'stop_after' => $operating['stop_after'],
            ],
            'seasonality_intelligence' => $seasonalityIntelligence,
            'trend_intelligence' => $trendIntelligence,
            'market_intelligence' => $marketIntelligence,
            'schedule_intelligence' => $scheduleIntelligence,
            'experiment_intelligence' => $experimentIntelligence,
            'agent_health' => $agentHealth,
            'recent_content' => $media->take(24)->map(
                fn (SocialMediaItem $item): array => [
                    'format' => $this->format($item),
                    'caption' => mb_substr(trim((string) $item->caption), 0, 600),
                    'published_at' => $item->published_at?->toIso8601String(),
                    'reach' => $item->latestInsight?->reach,
                    'views' => $item->latestInsight?->views,
                    'total_interactions' => $item->latestInsight?->total_interactions,
                    'saved' => $item->latestInsight?->saved,
                    'shares' => $item->latestInsight?->shares,
                    'permalink' => $item->permalink,
                ],
            )->values()->all(),
            'rules' => [
                'director_authority' => 'advisory_only',
                'execution_is_owned_by_downstream_orchestrator' => true,
                'director_must_not_publish_or_approve' => true,
                'low_confidence_is_exploratory' => true,
                'objective' => 'Increase sustainable orders and revenue first; use qualified purchase intent as a proxy when sales attribution is unavailable; treat engagement and reach as supporting signals.',
                'decision_policy' => 'Prefer verified commercial outcomes when available, then medium/high-confidence purchase-intent and tenant performance evidence; use low-confidence signals only for exploration; actively diversify high-fatigue concepts.',
                'media_seasonality_rule' => 'Use asset seasonal_fit and occasion_fit together with seasonality_intelligence calendar timing. Treat them as creative suitability signals, never as proof of current events, weather, stock, offers or demand.',
                'media_domain_rule' => 'Use tenant-specific business_entities and business_attributes to understand real source media. These are visual recognition hints with confidence, not verified inventory, availability, exact identity or business facts.',
                'external_market_rule' => 'Market Intelligence is current public evidence and hypothesis support, never tenant factual authority. Only verified Business Knowledge can establish what the tenant actually sells, offers, stocks, prices or promises.',
            ],
        ];
    }

    /**
     * @param Collection<int,SocialMediaItem> $media
     * @return list<array<string,mixed>>
     */
    private function grouped(Collection $media, Tenant $tenant, string $dimension): array
    {
        return $media
            ->groupBy(function (SocialMediaItem $item) use ($tenant, $dimension): string {
                if ($dimension === 'format') {
                    return $this->format($item);
                }
                return $item->published_at
                    ? $item->published_at->setTimezone($tenant->timezone)->format('N-H')
                    : 'unknown';
            })
            ->filter(static fn (Collection $group, string $value): bool => $value !== 'unknown')
            ->map(function (Collection $group, string $value): array {
                $reach = (int) $group->sum(
                    fn (SocialMediaItem $item): int => (int) ($item->latestInsight?->reach ?? 0),
                );
                $interactions = (int) $group->sum(
                    fn (SocialMediaItem $item): int => (int) ($item->latestInsight?->total_interactions ?? 0),
                );

                return [
                    'value' => $value,
                    'sample_size' => $group->count(),
                    'average_reach' => $group->count() ? (int) round($reach / $group->count()) : 0,
                    'total_reach' => $reach,
                    'average_engagement_rate' => $reach > 0
                        ? round(($interactions / $reach) * 100, 3)
                        : null,
                ];
            })
            ->sortByDesc(fn (array $row): array => [$row['average_reach'], $row['sample_size']])
            ->values()
            ->all();
    }

    private function format(SocialMediaItem $item): string
    {
        if (strtoupper((string) $item->media_product_type) === 'REELS') {
            return 'reel';
        }
        if (strtoupper((string) $item->media_type) === 'CAROUSEL_ALBUM') {
            return 'carousel';
        }
        return 'photo';
    }
}
