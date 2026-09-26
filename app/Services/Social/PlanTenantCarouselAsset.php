<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialContentCalendarItem;
use App\Models\Tenant;
use App\Services\OpenAI\OpenAiStructuredResponsesClient;
use RuntimeException;

final class PlanTenantCarouselAsset
{
    public function __construct(
        private readonly OpenAiStructuredResponsesClient $openai,
        private readonly BuildTenantVisualIntelligence $visualIntelligence,
    ) {}

    /** @return array<string,mixed> */
    public function plan(
        Tenant $tenant,
        SocialContentCalendarItem $calendarItem,
        array $revisionFeedback = [],
    ): array {
        $calendarItem->loadMissing('draft');

        $draft = $calendarItem->draft;

        if (! $draft || $draft->tenant_id !== $tenant->id) {
            throw new RuntimeException(
                'Calendar item draft is unavailable for carousel planning.',
            );
        }

        if ($draft->status !== 'approved' || $draft->content_type !== 'carousel') {
            throw new RuntimeException(
                'Carousel Planner requires a Critic-approved carousel draft.',
            );
        }

        $source = is_array($draft->source_snapshot)
            ? $draft->source_snapshot
            : [];
        $businessFacts = is_array($source['business_facts'] ?? null)
            ? $source['business_facts']
            : [];

        $result = $this->openai->generate(
            'tenant_carousel_visual_plan',
            $this->schema(),
            $this->instructions(),
            [
                'business_facts' => $businessFacts,
                'draft' => [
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
                'visual_intelligence' => $this->visualIntelligence->build(
                    $tenant,
                    120,
                ),
                'revision_feedback' => $revisionFeedback,
                'constraints' => [
                    'slide_count' => 4,
                    'output_ratio' => '4:5',
                    'visible_text_allowed' => false,
                    'logos_allowed' => false,
                    'watermarks_allowed' => false,
                ],
            ],
            (string) config(
                'social.openai.carousel.planner_model',
                config('social.openai.director.model', 'gpt-5.6'),
            ),
            'medium',
            3200,
        );

        $slides = is_array($result['slides'] ?? null)
            ? array_values(array_filter($result['slides'], 'is_array'))
            : [];

        if (count($slides) !== 4) {
            throw new RuntimeException(
                'Carousel Planner must return exactly four slides.',
            );
        }

        foreach ($slides as $index => $slide) {
            if ((int) ($slide['slide_index'] ?? 0) !== $index + 1) {
                throw new RuntimeException(
                    'Carousel Planner returned an invalid slide sequence.',
                );
            }
        }

        return [
            'theme' => mb_substr(
                trim((string) ($result['theme'] ?? '')),
                0,
                500,
            ),
            'continuity' => mb_substr(
                trim((string) ($result['continuity'] ?? '')),
                0,
                800,
            ),
            'slides' => array_map(
                static fn (array $slide): array => [
                    'slide_index' => (int) $slide['slide_index'],
                    'role' => (string) $slide['role'],
                    'visual_direction' => mb_substr(
                        trim((string) $slide['visual_direction']),
                        0,
                        1400,
                    ),
                    'composition' => mb_substr(
                        trim((string) $slide['composition']),
                        0,
                        700,
                    ),
                    'alt_text' => mb_substr(
                        trim((string) $slide['alt_text']),
                        0,
                        500,
                    ),
                ],
                $slides,
            ),
            'rationale' => mb_substr(
                trim((string) ($result['rationale'] ?? '')),
                0,
                1200,
            ),
            'evidence' => collect(
                is_array($result['evidence'] ?? null)
                    ? $result['evidence']
                    : [],
            )
                ->filter(static fn ($item): bool =>
                    is_string($item) && trim($item) !== ''
                )
                ->map(static fn (string $item): string =>
                    mb_substr(trim($item), 0, 500)
                )
                ->take(6)
                ->values()
                ->all(),
        ];
    }

    /** @return array<string,mixed> */
    private function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'theme' => ['type' => 'string'],
                'continuity' => ['type' => 'string'],
                'slides' => [
                    'type' => 'array',
                    'minItems' => 4,
                    'maxItems' => 4,
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'slide_index' => [
                                'type' => 'integer',
                                'minimum' => 1,
                                'maximum' => 4,
                            ],
                            'role' => [
                                'type' => 'string',
                                'enum' => [
                                    'cover',
                                    'context',
                                    'value',
                                    'close',
                                ],
                            ],
                            'visual_direction' => ['type' => 'string'],
                            'composition' => ['type' => 'string'],
                            'alt_text' => ['type' => 'string'],
                        ],
                        'required' => [
                            'slide_index',
                            'role',
                            'visual_direction',
                            'composition',
                            'alt_text',
                        ],
                        'additionalProperties' => false,
                    ],
                ],
                'rationale' => ['type' => 'string'],
                'evidence' => [
                    'type' => 'array',
                    'maxItems' => 6,
                    'items' => ['type' => 'string'],
                ],
            ],
            'required' => [
                'theme',
                'continuity',
                'slides',
                'rationale',
                'evidence',
            ],
            'additionalProperties' => false,
        ];
    }

    private function instructions(): string
    {
        return <<<'PROMPT'
Act as a senior organic Instagram carousel art director for one isolated business tenant.

Create exactly four visually coherent 4:5 slides for one carousel draft.

Slide roles:
1. cover — strongest visual hook
2. context — broaden the idea without repeating slide 1
3. value — strongest useful or emotional visual progression
4. close — visually resolves the sequence and supports the CTA mood

Rules:
- business_facts are the only factual authority for specific business claims.
- visual_intelligence is observational performance evidence. Only medium/high-confidence patterns may materially steer the plan; low-confidence patterns are exploratory.
- INVENTORY GROUNDING IS THE #1 VISUAL RULE. Carousel slides will be generated from real client-owned Media Library references. Plan directions that can be executed while preserving those real products/subjects.
- Do not invent products, flower varieties, bouquet ingredients, packaging styles, services, prices, locations, landmarks, events, availability, testimonials, awards, uniforms, official affiliations or people.
- Never require the generator to add or substitute sellable products that may not exist in the business inventory.
- If the draft is more specific than the verified facts or available real-media grounding can safely support, simplify the visual treatment instead of inventing inventory.
- Each slide must be visually distinct but clearly part of one set through composition, lighting, palette, subject treatment or camera language.
- The images themselves will be generated WITHOUT visible text. Do not depend on typography, labels, signs, logos, captions, watermarks, price tags, QR codes or UI to communicate the slide.
- visual_direction describes what should be visibly generated.
- composition describes framing/camera/layout only.
- alt_text must describe only what the planned image should visibly contain and must not introduce unsupported facts.
- revision_feedback, when supplied, comes from visual QC. Correct those problems without changing the approved content strategy or inventing facts.
- Do not identify people or infer sensitive traits.
PROMPT;
    }
}
