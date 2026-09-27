<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialContentCalendarItem;
use App\Models\SocialSourceAsset;
use App\Models\Tenant;
use App\Services\OpenAI\OpenAiStructuredResponsesClient;
use RuntimeException;
use Throwable;

final class SelectTenantSourceImage
{
    public function __construct(
        private readonly OpenAiStructuredResponsesClient $openai,
        private readonly BuildTenantSeasonalityIntelligence $seasonality,
    ) {}

    /** @return array{asset:SocialSourceAsset,confidence:string,rationale:string}|null */
    public function select(
        Tenant $tenant,
        SocialContentCalendarItem $calendarItem,
        array $revisionFeedback = [],
    ): ?array {
        $calendarItem->loadMissing('draft');
        $draft = $calendarItem->draft;

        if (! $draft
            || $draft->tenant_id !== $tenant->id
            || ! in_array($draft->content_type, ['photo', 'story'], true)
            || $draft->status !== 'approved') {
            return null;
        }

        $explicit = $this->explicitSourceAsset(
            $tenant,
            $draft->visual_brief,
        );

        if ($explicit) {
            return [
                'asset' => $explicit,
                'confidence' => 'high',
                'rationale' => sprintf(
                    'The approved visual brief explicitly requires Media Library asset #%d, so the inventory-grounding selector honors that exact tenant-owned source.',
                    $explicit->id,
                ),
            ];
        }

        $candidates = SocialSourceAsset::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'active')
            ->where('ai_enabled', true)
            ->where('asset_type', 'image')
            ->latest('id')
            ->limit(80)
            ->get()
            ->filter(static function (SocialSourceAsset $asset): bool {
                $metadata = is_array($asset->metadata) ? $asset->metadata : [];

                $profile = is_array($metadata['image_profile'] ?? null)
                    ? $metadata['image_profile']
                    : null;

                return is_array($profile)
                    && (int) ($profile['profile_version'] ?? 1) >= AnalyzeTenantSourceImage::PROFILE_VERSION;
            })
            ->map(function (SocialSourceAsset $asset) use ($draft): array {
                $metadata = is_array($asset->metadata) ? $asset->metadata : [];
                $profile = is_array($metadata['image_profile'] ?? null)
                    ? $metadata['image_profile']
                    : [];

                return [
                    'asset' => $asset,
                    'prefilter_score' => $this->prefilterScore($asset, $profile, $draft),
                    'payload' => [
                        'source_asset_id' => $asset->id,
                        'title' => $asset->title,
                        'alt_text' => $asset->alt_text,
                        'orientation' => $asset->orientation,
                        'width' => $asset->width,
                        'height' => $asset->height,
                        'user_tags' => $asset->tags ?? [],
                        'image_profile' => $profile,
                        'usage_count' => (int) $asset->usage_count,
                        'last_used_at' => $asset->last_used_at?->toIso8601String(),
                    ],
                ];
            })
            ->sortByDesc('prefilter_score')
            ->take(12)
            ->values();

        if ($candidates->isEmpty()) {
            return null;
        }

        $source = is_array($draft->source_snapshot) ? $draft->source_snapshot : [];
        $businessFacts = is_array($source['business_facts'] ?? null)
            ? $source['business_facts']
            : [];

        try {
            $result = $this->openai->generate(
                'tenant_source_image_selection',
                $this->schema(),
                $this->instructions(),
                [
                    'business_facts' => $businessFacts,
                    'seasonality_context' => $this->seasonality->build($tenant, 365, 3),
                    'human_visual_feedback' => $revisionFeedback,
                    'approved_draft' => [
                        'language' => $draft->language,
                        'funnel_stage' => $draft->funnel_stage,
                        'target_audience' => $draft->target_audience,
                        'content_pillar' => $draft->content_pillar,
                        'angle' => $draft->angle,
                        'hook' => $draft->hook,
                        'headline' => $draft->headline,
                        'caption' => $draft->caption,
                        'cta' => $draft->cta,
                        'visual_brief' => $draft->visual_brief,
                    ],
                    'source_image_candidates' => $candidates
                        ->map(static fn (array $row): array => [
                            ...$row['payload'],
                            'prefilter_score' => $row['prefilter_score'],
                        ])
                        ->all(),
                ],
                (string) config(
                    'social.openai.visual.intelligence_model',
                    config('social.openai.director.model', 'gpt-5.6'),
                ),
                'low',
                1600,
            );
        } catch (Throwable) {
            return null;
        }

        $confidence = in_array(
            $result['confidence'] ?? null,
            ['low', 'medium', 'high'],
            true,
        ) ? (string) $result['confidence'] : 'low';

        if (($result['use_source'] ?? false) !== true
            || ! in_array($confidence, ['medium', 'high'], true)) {
            return null;
        }

        $selectedId = (int) ($result['source_asset_id'] ?? 0);
        $selected = $candidates->first(
            static fn (array $row): bool =>
                (int) $row['asset']->id === $selectedId,
        );

        if (! is_array($selected)) {
            return null;
        }

        return [
            'asset' => $selected['asset'],
            'confidence' => $confidence,
            'rationale' => mb_substr(
                trim((string) ($result['rationale'] ?? '')),
                0,
                1200,
            ),
        ];
    }

    private function explicitSourceAsset(
        Tenant $tenant,
        ?string $visualBrief,
    ): ?SocialSourceAsset {
        if (! is_string($visualBrief) || trim($visualBrief) === '') {
            return null;
        }

        if (! preg_match(
            '/\\b(?:uploaded\\s+|media\\s+library\\s+)?asset\\s*#?\\s*(\\d+)\\b/i',
            $visualBrief,
            $matches,
        )) {
            return null;
        }

        $assetId = (int) ($matches[1] ?? 0);
        if ($assetId <= 0) {
            return null;
        }

        return SocialSourceAsset::query()
            ->where('tenant_id', $tenant->id)
            ->whereKey($assetId)
            ->where('status', 'active')
            ->where('ai_enabled', true)
            ->where('asset_type', 'image')
            ->first();
    }

    /** @param array<string,mixed> $profile */
    private function prefilterScore(
        SocialSourceAsset $asset,
        array $profile,
        $draft,
    ): float {
        $score = 0.0;

        $score += match ($asset->orientation) {
            'vertical' => 18,
            'square' => 14,
            'horizontal' => 5,
            default => 0,
        };

        $score += match ((string) ($profile['confidence'] ?? 'low')) {
            'high' => 12,
            'medium' => 7,
            default => 2,
        };

        $draftTokens = $this->tokens(implode(' ', array_filter([
            $draft->content_pillar,
            $draft->angle,
            $draft->hook,
            $draft->headline,
            $draft->visual_brief,
        ])));

        $assetTokens = $this->tokens(implode(' ', array_filter([
            $asset->title,
            $asset->alt_text,
            implode(' ', is_array($asset->tags) ? $asset->tags : []),
            (string) ($profile['summary'] ?? ''),
            (string) ($profile['domain_summary'] ?? ''),
            implode(
                ' ',
                collect(is_array($profile['business_entities'] ?? null)
                    ? $profile['business_entities']
                    : [])
                    ->filter(static fn ($value): bool => is_array($value))
                    ->map(static fn (array $entity): string =>
                        trim((string) ($entity['category'] ?? '')).' '.
                        trim((string) ($entity['name'] ?? ''))
                    )
                    ->all(),
            ),
            implode(
                ' ',
                collect(is_array($profile['business_attributes'] ?? null)
                    ? $profile['business_attributes']
                    : [])
                    ->filter(static fn ($value): bool => is_array($value))
                    ->map(static fn (array $attribute): string =>
                        trim((string) ($attribute['key'] ?? '')).' '.
                        trim((string) ($attribute['value'] ?? ''))
                    )
                    ->all(),
            ),
            implode(' ', is_array($profile['tags'] ?? null) ? $profile['tags'] : []),
            implode(
                ' ',
                is_array($profile['content_opportunities'] ?? null)
                    ? $profile['content_opportunities']
                    : [],
            ),
        ])));

        if ($draftTokens !== [] && $assetTokens !== []) {
            $intersection = count(array_intersect($draftTokens, $assetTokens));
            $union = count(array_unique([...$draftTokens, ...$assetTokens]));
            $score += $union > 0 ? ($intersection / $union) * 55 : 0;
        }

        $score -= min(35, ((int) $asset->usage_count) * 7);

        if ($asset->last_used_at?->gt(now()->subDays(14))) {
            $score -= 18;
        }

        return round($score, 3);
    }

    /** @return list<string> */
    private function tokens(string $text): array
    {
        $text = mb_strtolower(trim($text));
        preg_match_all('/[\pL\pN]{3,}/u', $text, $matches);

        return collect($matches[0] ?? [])
            ->unique()
            ->take(80)
            ->values()
            ->all();
    }

    /** @return array<string,mixed> */
    private function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'use_source' => ['type' => 'boolean'],
                'source_asset_id' => ['type' => 'integer', 'minimum' => 0],
                'confidence' => [
                    'type' => 'string',
                    'enum' => ['low', 'medium', 'high'],
                ],
                'rationale' => ['type' => 'string'],
            ],
            'required' => [
                'use_source',
                'source_asset_id',
                'confidence',
                'rationale',
            ],
            'additionalProperties' => false,
        ];
    }

    private function instructions(): string
    {
        return <<<'PROMPT'
Act as a senior organic Instagram visual planner for one isolated business tenant.

Decide whether one of the supplied REAL client-owned source images should be used for this approved photo or Story creative instead of generating a new image.

Rules:
- INVENTORY GROUNDING IS THE #1 RULE. Prefer real source media whenever the draft would visibly depict a product, bouquet, flower mix, packaging, destination, vehicle, food item or other concrete business offering.
- Select a source only when its visible subject credibly supports what the draft wants to show. If no candidate supports the sellable subject, return use_source=false; the downstream Visual Creator will stop rather than invent inventory.
- For Story content, the selected source must tolerate a vertical 9:16 composition without losing the important subject.
- Select only from source_image_candidates.
- If none is a strong, credible fit, set use_source=false and source_asset_id=0.
- Do not stretch a weak match merely to use existing media.
- business_facts and the approved draft are factual authority. Candidate image metadata is descriptive visual evidence only.
- Never invent products, services, locations, people, events, prices, availability, reviews, awards, guarantees or other facts.
- Prefer unused or less-recently-used media when quality and relevance are comparable.
- Avoid repeatedly selecting the same asset.
- Use seasonality_context together with each candidate image_profile.seasonality, seasonal_fit, occasion_fit and seasonal_signals as timing relevance signals.
- Seasonal suitability is supportive evidence, never proof that an event, offer, weather condition or product availability is current.
- Do not force a seasonal asset merely because the calendar is near a season; the approved draft remains primary.
- Use image_profile.domain_summary, business_entities and business_attributes to understand tenant-specific visible subjects such as flower types, destination types, car parts, food items or other domain entities when relevant.
- Low-confidence entity recognition is only a weak hint and must not become a factual claim in copy.
- A strong selection should support the content pillar, angle, hook and visual brief while preserving brand credibility.
PROMPT;
    }
}
