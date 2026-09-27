<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialContentCalendarItem;
use App\Models\Tenant;
use App\Services\OpenAI\OpenAiStructuredResponsesClient;
use Throwable;

final class RouteApprovalFeedback
{
    public function __construct(
        private readonly OpenAiStructuredResponsesClient $openai,
    ) {}

    /**
     * @return array{
     *   scope:string,
     *   summary:string,
     *   copy_instructions:string,
     *   visual_instructions:string,
     *   requires_ai_image_edit:bool,
     *   replace_source:bool,
     *   confidence:string
     * }
     */
    public function route(
        Tenant $tenant,
        SocialContentCalendarItem $item,
        string $feedback,
    ): array {
        $item->loadMissing('draft');
        $draft = $item->draft;

        try {
            $decoded = $this->openai->generate(
                'approval_feedback_routing',
                $this->schema(),
                $this->instructions(),
                [
                    'human_feedback' => $feedback,
                    'content' => [
                        'content_type' => $draft?->content_type,
                        'headline' => $draft?->headline,
                        'caption' => $draft?->caption,
                        'cta' => $draft?->cta,
                        'visual_brief' => $draft?->visual_brief,
                    ],
                    'visual_policy' => [
                        'allow_ai_images' =>
                            $tenant->settings()->value('allow_ai_images') !== false,
                    ],
                ],
                (string) config('social.openai.critic.model', 'gpt-5.6'),
                'low',
                900,
            );

            return [
                'scope' => in_array(
                    $decoded['scope'] ?? null,
                    ['copy', 'visual', 'both'],
                    true,
                ) ? (string) $decoded['scope'] : 'both',
                'summary' => $this->text(
                    $decoded['summary'] ?? $feedback,
                    1000,
                ),
                'copy_instructions' => $this->text(
                    $decoded['copy_instructions'] ?? '',
                    1600,
                ),
                'visual_instructions' => $this->text(
                    $decoded['visual_instructions'] ?? '',
                    1600,
                ),
                'requires_ai_image_edit' =>
                    (bool) ($decoded['requires_ai_image_edit'] ?? false),
                'replace_source' =>
                    (bool) ($decoded['replace_source'] ?? false),
                'confidence' => in_array(
                    $decoded['confidence'] ?? null,
                    ['low', 'medium', 'high'],
                    true,
                ) ? (string) $decoded['confidence'] : 'medium',
            ];
        } catch (Throwable $exception) {
            report($exception);

            return $this->fallback($feedback);
        }
    }

    /** @return array<string,mixed> */
    private function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'scope' => [
                    'type' => 'string',
                    'enum' => ['copy', 'visual', 'both'],
                ],
                'summary' => ['type' => 'string'],
                'copy_instructions' => ['type' => 'string'],
                'visual_instructions' => ['type' => 'string'],
                'requires_ai_image_edit' => ['type' => 'boolean'],
                'replace_source' => ['type' => 'boolean'],
                'confidence' => [
                    'type' => 'string',
                    'enum' => ['low', 'medium', 'high'],
                ],
            ],
            'required' => [
                'scope',
                'summary',
                'copy_instructions',
                'visual_instructions',
                'requires_ai_image_edit',
                'replace_source',
                'confidence',
            ],
            'additionalProperties' => false,
        ];
    }

    private function instructions(): string
    {
        return <<<'PROMPT'
Classify a human approval-change request for one Instagram content item.

Return scope:
- copy: only caption/headline/hook/CTA/hashtags/text wording must change.
- visual: only image/video/carousel/story source, crop, styling, composition, overlay, background or visual brief must change.
- both: both copy and visual must change.

Write concise actionable copy_instructions and visual_instructions.
Never invent business facts.
Set replace_source=true only when the human clearly asks for another/different source image or product photo.
Set requires_ai_image_edit=true only when satisfying the visual request requires generative image editing rather than selecting/cropping/rendering tenant-owned real media.
Text/caption changes alone never require AI image editing.
PROMPT;
    }

    /**
     * @return array{
     *   scope:string,
     *   summary:string,
     *   copy_instructions:string,
     *   visual_instructions:string,
     *   requires_ai_image_edit:bool,
     *   replace_source:bool,
     *   confidence:string
     * }
     */
    private function fallback(string $feedback): array
    {
        $normalized = mb_strtolower($feedback);

        $visualWords = [
            'image', 'photo', 'visual', 'picture', 'background', 'crop',
            'carousel', 'story', 'reel', 'цвет', 'фото', 'изображ',
            'фон', 'картин', 'նկար', 'ֆոն',
        ];
        $copyWords = [
            'caption', 'headline', 'hook', 'cta', 'hashtag', 'text',
            'copy', 'описан', 'текст', 'заголов', 'подпис', 'տեքստ',
            'վերնագիր',
        ];

        $hasVisual = collect($visualWords)
            ->contains(fn (string $word): bool =>
                str_contains($normalized, $word)
            );
        $hasCopy = collect($copyWords)
            ->contains(fn (string $word): bool =>
                str_contains($normalized, $word)
            );

        $scope = $hasVisual && ! $hasCopy
            ? 'visual'
            : ($hasCopy && ! $hasVisual ? 'copy' : 'both');

        $replaceSource =
            str_contains($normalized, 'another photo')
            || str_contains($normalized, 'different photo')
            || str_contains($normalized, 'другое фото')
            || str_contains($normalized, 'другую фото')
            || str_contains($normalized, 'այլ նկար');

        return [
            'scope' => $scope,
            'summary' => $this->text($feedback, 1000),
            'copy_instructions' => in_array(
                $scope,
                ['copy', 'both'],
                true,
            ) ? $this->text($feedback, 1600) : '',
            'visual_instructions' => in_array(
                $scope,
                ['visual', 'both'],
                true,
            ) ? $this->text($feedback, 1600) : '',
            'requires_ai_image_edit' => false,
            'replace_source' => $replaceSource,
            'confidence' => 'low',
        ];
    }

    private function text(mixed $value, int $limit): string
    {
        return mb_substr(
            trim(is_string($value) ? $value : ''),
            0,
            $limit,
        );
    }
}
