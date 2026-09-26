<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialVisualAsset;
use App\Models\Tenant;
use App\Services\OpenAI\OpenAiStructuredResponsesClient;
use Throwable;

final class BuildStoryOverlayPlan
{
    public const MODES = ['auto', 'poll', 'cta', 'minimal', 'none'];

    public function __construct(
        private readonly OpenAiStructuredResponsesClient $openai,
    ) {}

    /** @return array<string,mixed> */
    public function build(
        Tenant $tenant,
        SocialVisualAsset $asset,
        string $mode = 'auto',
    ): array {
        $mode = in_array($mode, self::MODES, true) ? $mode : 'auto';

        $asset->loadMissing('draft');
        $draft = $asset->draft;

        if (! $draft || $draft->content_type !== 'story' || $mode === 'none') {
            return $this->emptyPlan();
        }

        $source = is_array($draft->source_snapshot) ? $draft->source_snapshot : [];
        $businessFacts = is_array($source['business_facts'] ?? null)
            ? $source['business_facts']
            : [];
        $metadata = is_array($asset->metadata) ? $asset->metadata : [];

        $connection = $tenant->socialConnections()
            ->where('platform', 'instagram')
            ->where('status', 'active')
            ->latest('id')
            ->first();
        $handle = is_string($connection?->username)
            && trim((string) $connection->username) !== ''
                ? '@'.ltrim(trim((string) $connection->username), '@')
                : '';

        try {
            $result = $this->openai->generate(
                'story_overlay_plan',
                $this->schema(),
                $this->instructions(),
                [
                    'requested_mode' => $mode,
                    'business_facts' => $businessFacts,
                    'approved_story_draft' => [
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
                    'instagram_handle' => $handle,
                    'visual_context' => [
                        'origin' => $metadata['origin'] ?? null,
                        'source_media_asset_id' => $metadata['source_media_asset_id'] ?? null,
                        'trend_context' => $metadata['trend_context'] ?? [],
                        'seasonality_context' => $metadata['seasonality_context'] ?? [],
                    ],
                ],
                (string) config(
                    'social.openai.visual.intelligence_model',
                    config('social.openai.director.model', 'gpt-5.6'),
                ),
                'low',
                1800,
            );

            return $this->sanitize($result, $mode, $handle);
        } catch (Throwable $exception) {
            report($exception);

            return $this->fallback($asset, $mode, $handle);
        }
    }

    /** @return array<string,mixed> */
    private function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'template' => [
                    'type' => 'string',
                    'enum' => ['headline_cta', 'poll_cta', 'minimal_premium', 'none'],
                ],
                'eyebrow' => ['type' => 'string', 'maxLength' => 30],
                'headline' => ['type' => 'string', 'maxLength' => 70],
                'subheadline' => ['type' => 'string', 'maxLength' => 120],
                'cta' => ['type' => 'string', 'maxLength' => 50],
                'handle' => ['type' => 'string', 'maxLength' => 40],
                'poll_question' => ['type' => 'string', 'maxLength' => 60],
                'poll_options' => [
                    'type' => 'array',
                    'maxItems' => 2,
                    'items' => ['type' => 'string', 'maxLength' => 18],
                ],
                'rationale' => ['type' => 'string', 'maxLength' => 500],
            ],
            'required' => [
                'template',
                'eyebrow',
                'headline',
                'subheadline',
                'cta',
                'handle',
                'poll_question',
                'poll_options',
                'rationale',
            ],
            'additionalProperties' => false,
        ];
    }

    private function instructions(): string
    {
        return <<<'PROMPT'
You are the Story Overlay Planner for a professional Instagram marketing system.

Create a concise overlay plan for an already approved Instagram Image Story.

Rules:
- Use ONLY the supplied approved draft and verified business facts as factual authority.
- Keep all public-facing copy in the approved draft language.
- Do not invent prices, discounts, delivery promises, availability, urgency, awards, testimonials, locations, product ingredients, holidays, events, or claims.
- A reliable trend signal may influence wording style or creative framing, but must never become an unsupported public claim such as "trending now".
- The Instagram handle may be used exactly as supplied.
- Preserve the approved CTA intent. If the CTA would make an unsupported claim, generalize it safely.
- Keep copy short enough for a premium Story. Prefer one strong hook, one short support line, and one CTA.
- "poll_cta" is a visual poll-style graphic baked into the image, not a native Instagram interactive sticker. Phrase it as a simple engagement question and two very short answer choices. Do not imply tapping will trigger real Instagram functionality.
- For requested_mode=poll, template must be poll_cta.
- For requested_mode=cta, template must be headline_cta.
- For requested_mode=minimal, template must be minimal_premium.
- For requested_mode=auto, choose the least cluttered useful template. Use poll_cta only when engagement/replies are clearly aligned with the approved draft.
- Do not output emoji unless it materially improves the approved brand tone.
- No hashtags inside the overlay.
- Do not repeat the same sentence in multiple fields.
- If a field is not useful, return an empty string or empty array.

Return only the requested structured plan.
PROMPT;
    }

    /** @param array<string,mixed> $raw
     *  @return array<string,mixed>
     */
    private function sanitize(array $raw, string $mode, string $handle): array
    {
        $forcedTemplate = match ($mode) {
            'poll' => 'poll_cta',
            'cta' => 'headline_cta',
            'minimal' => 'minimal_premium',
            'none' => 'none',
            default => null,
        };

        $template = $forcedTemplate
            ?? (in_array(
                $raw['template'] ?? null,
                ['headline_cta', 'poll_cta', 'minimal_premium', 'none'],
                true,
            ) ? (string) $raw['template'] : 'headline_cta');

        $options = collect(is_array($raw['poll_options'] ?? null)
            ? $raw['poll_options']
            : [])
            ->filter(static fn ($value): bool => is_string($value) && trim($value) !== '')
            ->map(static fn (string $value): string => mb_substr(trim($value), 0, 18))
            ->take(2)
            ->values()
            ->all();

        if ($template === 'poll_cta' && count($options) < 2) {
            $template = 'headline_cta';
            $options = [];
        }

        return [
            'template' => $template,
            'eyebrow' => $this->string($raw['eyebrow'] ?? '', 30),
            'headline' => $this->string($raw['headline'] ?? '', 70),
            'subheadline' => $this->string($raw['subheadline'] ?? '', 120),
            'cta' => $this->string($raw['cta'] ?? '', 50),
            'handle' => $handle !== ''
                ? $handle
                : $this->string($raw['handle'] ?? '', 40),
            'poll_question' => $template === 'poll_cta'
                ? $this->string($raw['poll_question'] ?? '', 60)
                : '',
            'poll_options' => $template === 'poll_cta' ? $options : [],
            'rationale' => $this->string($raw['rationale'] ?? '', 500),
        ];
    }

    /** @return array<string,mixed> */
    private function fallback(
        SocialVisualAsset $asset,
        string $mode,
        string $handle,
    ): array {
        $draft = $asset->draft;
        if (! $draft) {
            return $this->emptyPlan();
        }

        $template = match ($mode) {
            'minimal' => 'minimal_premium',
            'poll' => $draft->language === 'en' ? 'poll_cta' : 'headline_cta',
            'none' => 'none',
            default => 'headline_cta',
        };

        $headline = $this->string(
            trim((string) ($draft->hook ?: $draft->headline)),
            70,
        );
        $subheadline = $this->firstSentence((string) $draft->caption, 120);
        $cta = $this->string((string) $draft->cta, 50);

        return [
            'template' => $template,
            'eyebrow' => '',
            'headline' => $headline,
            'subheadline' => $subheadline,
            'cta' => $cta,
            'handle' => $handle,
            'poll_question' => $template === 'poll_cta'
                ? 'Would you choose this?'
                : '',
            'poll_options' => $template === 'poll_cta'
                ? ['YES', 'OF COURSE']
                : [],
            'rationale' => 'Safe fallback plan generated from the approved Story draft.',
        ];
    }

    /** @return array<string,mixed> */
    private function emptyPlan(): array
    {
        return [
            'template' => 'none',
            'eyebrow' => '',
            'headline' => '',
            'subheadline' => '',
            'cta' => '',
            'handle' => '',
            'poll_question' => '',
            'poll_options' => [],
            'rationale' => 'Story overlay disabled.',
        ];
    }

    private function string(mixed $value, int $limit): string
    {
        return mb_substr(trim(is_string($value) ? $value : ''), 0, $limit);
    }

    private function firstSentence(string $value, int $limit): string
    {
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
        if ($value === '') {
            return '';
        }

        $parts = preg_split('/(?<=[.!?])\s+/u', $value, 2);
        $sentence = is_array($parts) && isset($parts[0]) ? $parts[0] : $value;

        return mb_substr(trim($sentence), 0, $limit);
    }
}
