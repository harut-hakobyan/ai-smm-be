<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialContentDraft;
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
        bool $allowRetry = true,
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

        $input = [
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
                'revision_feedback' => $metadata['revision_feedback'] ?? [],
            ],
        ];

        try {
            $result = $this->openai->generate(
                'story_overlay_plan',
                $this->schema(),
                $this->instructions(),
                $input,
                (string) config(
                    'social.openai.visual.intelligence_model',
                    config('social.openai.director.model', 'gpt-5.6'),
                ),
                'low',
                1800,
            );

            $plan = $this->sanitize($result, $mode, $handle, $draft);
            $issues = $this->copyQualityIssues($plan, (string) $draft->language);

            if ($issues !== [] && $allowRetry) {
                $retry = $this->openai->generate(
                    'story_overlay_plan_retry',
                    $this->schema(),
                    $this->instructions(),
                    [
                        ...$input,
                        'copy_quality_retry' => [
                            'previous_plan' => $plan,
                            'issues' => $issues,
                            'instruction' => 'Rewrite the overlay copy so every visible phrase is natural, complete, concise, and comfortably fits the stated limits. Do not merely truncate the previous wording.',
                        ],
                    ],
                    (string) config(
                        'social.openai.visual.intelligence_model',
                        config('social.openai.director.model', 'gpt-5.6'),
                    ),
                    'low',
                    1800,
                );

                $retryPlan = $this->sanitize($retry, $mode, $handle, $draft);

                if ($this->copyQualityIssues(
                    $retryPlan,
                    (string) $draft->language,
                ) === []) {
                    return $retryPlan;
                }

                return $this->fallback($asset, $mode, $handle);
            }

            return $issues === []
                ? $plan
                : $this->fallback($asset, $mode, $handle);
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
                'headline' => ['type' => 'string', 'maxLength' => 55],
                'subheadline' => ['type' => 'string', 'maxLength' => 80],
                'cta' => ['type' => 'string', 'maxLength' => 38],
                'handle' => ['type' => 'string', 'maxLength' => 40],
                'poll_question' => ['type' => 'string', 'maxLength' => 50],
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
- Hard copy targets: headline <=55 characters, subheadline <=80 characters, CTA <=38 characters, poll question <=50 characters.
- Every visible phrase must be grammatically complete and natural in the selected language. Never end a CTA or sentence with a dangling auxiliary, conjunction, determiner, preposition, unfinished contraction, dash, colon, semicolon, or ellipsis.
- Never create wording like "we'll" / "we will" without the action that follows it. Rewrite shorter instead of truncating.
- Prefer simple natural phrasing over poetic constructions that sound translated, awkward, or overly clever.
- For Armenian (hy/am), write idiomatic modern Eastern Armenian rather than literal word-for-word translation. Use natural Armenian punctuation and phrasing that a native social-media editor would publish. Avoid Russian/English sentence structure carried into Armenian.
- For Russian, write natural contemporary Russian rather than translated English syntax. For Persian, use natural contemporary Persian and appropriate punctuation.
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
    private function sanitize(
        array $raw,
        string $mode,
        string $handle,
        SocialContentDraft $draft,
    ): array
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
            'eyebrow' => $this->compact($raw['eyebrow'] ?? '', 30),
            'headline' => $this->completeOrFallback(
                $raw['headline'] ?? '',
                55,
                (string) ($draft->hook ?: $draft->headline),
                (string) $draft->language,
            ),
            'subheadline' => $this->completeOrFallback(
                $raw['subheadline'] ?? '',
                80,
                $this->firstSentence((string) $draft->caption, 80),
                (string) $draft->language,
            ),
            'cta' => $this->ctaOrFallback(
                $raw['cta'] ?? '',
                (string) $draft->cta,
                (string) $draft->language,
            ),
            'handle' => $handle !== ''
                ? $handle
                : $this->compact($raw['handle'] ?? '', 40),
            'poll_question' => $template === 'poll_cta'
                ? $this->completeOrFallback(
                    $raw['poll_question'] ?? '',
                    50,
                    '',
                    (string) $draft->language,
                )
                : '',
            'poll_options' => $template === 'poll_cta' ? $options : [],
            'rationale' => $this->compact($raw['rationale'] ?? '', 500),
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

        $headline = $this->completeOrFallback(
            (string) ($draft->hook ?: $draft->headline),
            55,
            '',
            (string) $draft->language,
        );
        $subheadline = $this->completeOrFallback(
            $this->firstSentence((string) $draft->caption, 80),
            80,
            '',
            (string) $draft->language,
        );
        $cta = $this->ctaOrFallback(
            (string) $draft->cta,
            '',
            (string) $draft->language,
        );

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

    private function compact(mixed $value, int $limit): string
    {
        $text = trim(preg_replace(
            '/\s+/u',
            ' ',
            is_string($value) ? $value : '',
        ) ?? '');

        if ($text === '' || mb_strlen($text) <= $limit) {
            return $text;
        }

        $slice = mb_substr($text, 0, $limit + 1);
        $space = mb_strrpos($slice, ' ');

        return rtrim(
            $space === false
                ? mb_substr($text, 0, $limit)
                : mb_substr($slice, 0, $space),
            " \t\n\r\0\x0B,;:—–-…",
        );
    }

    private function completeOrFallback(
        mixed $value,
        int $limit,
        string $fallback,
        string $language,
    ): string {
        $candidate = $this->normalized($value);

        if ($candidate !== ''
            && mb_strlen($candidate) <= $limit
            && ! $this->looksIncomplete($candidate, $language)) {
            return $candidate;
        }

        $fallbackCandidate = $this->normalized($fallback);

        return $fallbackCandidate !== ''
            && mb_strlen($fallbackCandidate) <= $limit
            && ! $this->looksIncomplete($fallbackCandidate, $language)
                ? $fallbackCandidate
                : '';
    }

    private function ctaOrFallback(
        mixed $value,
        string $fallback,
        string $language,
    ): string {
        $cta = $this->completeOrFallback(
            $value,
            38,
            $fallback,
            $language,
        );

        if ($cta !== '') {
            return $cta;
        }

        return match (true) {
            str_starts_with(strtolower($language), 'ru') =>
                'Напишите нам для деталей',
            str_starts_with(strtolower($language), 'hy'),
            str_starts_with(strtolower($language), 'am') =>
                'Գրեք մեզ մանրամասների համար',
            str_starts_with(strtolower($language), 'fa') =>
                'برای جزئیات پیام دهید',
            default => 'Message us for details',
        };
    }

    private function normalized(mixed $value): string
    {
        return trim(preg_replace(
            '/\s+/u',
            ' ',
            is_string($value) ? $value : '',
        ) ?? '');
    }

    /** @param array<string,mixed> $plan
     *  @return list<string>
     */
    private function copyQualityIssues(array $plan, string $language): array
    {
        $issues = [];

        foreach ([
            'headline' => 55,
            'subheadline' => 80,
            'cta' => 38,
            'poll_question' => 50,
        ] as $field => $limit) {
            $value = trim((string) ($plan[$field] ?? ''));

            if ($value === '') {
                continue;
            }

            if (mb_strlen($value) > $limit) {
                $issues[] = $field.' is too long';
            }

            if ($this->looksIncomplete($value, $language)) {
                $issues[] = $field.' appears grammatically incomplete';
            }
        }

        if (($plan['template'] ?? null) === 'poll_cta'
            && trim((string) ($plan['poll_question'] ?? '')) === '') {
            $issues[] = 'poll template needs a complete poll question';
        }

        if (in_array(
            $plan['template'] ?? null,
            ['headline_cta', 'poll_cta'],
            true,
        ) && trim((string) ($plan['cta'] ?? '')) === '') {
            $issues[] = 'CTA template needs a concise complete CTA';
        }

        $headline = mb_strtolower(trim((string) ($plan['headline'] ?? '')));
        $subheadline = mb_strtolower(trim((string) ($plan['subheadline'] ?? '')));
        if ($headline !== '' && $headline === $subheadline) {
            $issues[] = 'headline and subheadline duplicate each other';
        }

        return array_values(array_unique($issues));
    }

    private function looksIncomplete(string $text, string $language): bool
    {
        $text = trim($text);
        if ($text === '') {
            return false;
        }

        if (preg_match('/(?:[-–—,:;\/]|\.{2,}|…)$/u', $text) === 1) {
            return true;
        }

        if (str_starts_with(strtolower($language), 'en')) {
            return preg_match(
                "/\b(?:and|or|but|because|with|for|to|the|a|an|we|we['’]ll|you|your|our|of|in|on|at|is|are|will|can|could|would|should)$/iu",
                $text,
            ) === 1;
        }

        return false;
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
