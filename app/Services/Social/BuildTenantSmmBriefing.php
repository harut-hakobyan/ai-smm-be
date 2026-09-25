<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\BusinessKnowledgeItem;
use App\Models\SocialContentCalendarPlan;
use App\Models\SocialConversationSignal;
use App\Models\SocialLearningPattern;
use App\Models\SocialMediaItem;
use App\Models\SocialPublication;
use App\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

final class BuildTenantSmmBriefing
{
    public function __construct(
        private readonly RefreshSocialLearningPatterns $learning,
        private readonly BuildTenantAudienceIntelligence $audience,
        private readonly TenantContentFatigue $fatigue,
        private readonly BuildTenantSeasonalityIntelligence $seasonality,
        private readonly BuildTenantTrendIntelligence $trends,
        private readonly BuildTenantCampaignContext $campaigns,
        private readonly BuildTenantAgentHealth $agentHealth,
    ) {}

    /** @return array<string,mixed> */
    public function build(Tenant $tenant, int $days = 60): array
    {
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

        $conversationIntelligence = [
            'total_signals' => $conversationSignals->count(),
            'questions' => $conversationSignals->where('is_question', true)->count(),
            'ready_to_contact' => $conversationSignals
                ->where('planning_stage', 'ready_to_contact')
                ->count(),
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
        ];

        $settings = $tenant->settings()->first();
        $audienceIntelligence = $this->audience->forPlanner($tenant);
        $contentFatigue = $this->fatigue->forPlanner($tenant);
        $seasonalityIntelligence = $this->seasonality->forPlanner($tenant);
        $trendIntelligence = $this->trends->forPlanner($tenant);
        $campaignContext = $this->campaigns->dashboard($tenant);
        $agentHealth = ($settings?->agent_health_enabled ?? true)
            ? $this->agentHealth->build($tenant)
            : [
                'generated_at' => now()->toIso8601String(),
                'window_days' => 30,
                'agents' => [],
                'rules' => ['disabled' => true],
            ];

        $activePlan = SocialContentCalendarPlan::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'active')
            ->latest('id')
            ->first();

        $publicationCounts = SocialPublication::query()
            ->where('tenant_id', $tenant->id)
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status')
            ->map(static fn ($value): int => (int) $value)
            ->all();

        return [
            'tenant' => [
                'id' => $tenant->id,
                'name' => $tenant->name,
                'timezone' => $tenant->timezone,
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
            'audience_intelligence' => $audienceIntelligence,
            'content_fatigue' => $contentFatigue,
            'seasonality_intelligence' => $seasonalityIntelligence,
            'trend_intelligence' => $trendIntelligence,
            'campaign_context' => $campaignContext,
            'conversation_intelligence' => $conversationIntelligence,
            'agent_health' => $agentHealth,
            'operations' => [
                'autopilot_enabled' => $settings?->autopilot_enabled === true,
                'publishing_enabled' => $settings?->publishing_enabled === true,
                'approval_mode' => $settings?->approval_mode ?? 'approval_required',
                'active_calendar' => $activePlan ? [
                    'id' => $activePlan->id,
                    'confidence' => $activePlan->confidence,
                    'starts_on' => $activePlan->starts_on?->toDateString(),
                    'ends_on' => $activePlan->ends_on?->toDateString(),
                    'planned_items' => $activePlan->planned_items,
                    'recommended_posts_per_week' => $activePlan->recommended_posts_per_week,
                ] : null,
                'publication_status_counts' => $publicationCounts,
            ],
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
                'shadow_mode' => true,
                'publishing_allowed' => false,
                'autopilot_allowed' => false,
                'low_confidence_is_exploratory' => true,
                'audience_patterns_are_content_level_not_demographic' => true,
                'fatigue_high_similarity_requires_diversification' => true,
                'trend_evidence_is_inspiration_not_business_fact' => true,
                'seasonality_is_context_not_operational_availability' => true,
                'campaign_never_overrides_downstream_safety' => true,
                'agent_health_is_diagnostic_not_authority' => true,
                'objective' => 'sustainable organic social performance and useful brand content',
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
