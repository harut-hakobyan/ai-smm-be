<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialVisualAsset;
use App\Models\Tenant;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

final class AnalyzeStoryOverlayPlacement
{
    /** @param array<string,mixed> $overlayPlan
     *  @return array<string,mixed>
     */
    public function analyze(
        Tenant $tenant,
        SocialVisualAsset $asset,
        array $overlayPlan,
    ): array {
        $asset->loadMissing('draft');

        if ($asset->tenant_id !== $tenant->id
            || $asset->purpose !== 'story_image'
            || ! $asset->draft) {
            return $this->fallback($asset);
        }

        $disk = Storage::disk($asset->disk);
        if (! $disk->exists($asset->path)) {
            return $this->fallback($asset);
        }

        $bytes = $disk->get($asset->path);
        if (! is_string($bytes) || strlen($bytes) < 1024) {
            return $this->fallback($asset);
        }

        $draft = $asset->draft;
        $source = is_array($draft->source_snapshot) ? $draft->source_snapshot : [];
        $businessFacts = is_array($source['business_facts'] ?? null)
            ? $source['business_facts']
            : [];
        $metadata = is_array($asset->metadata) ? $asset->metadata : [];
        $preferredStyle = (string) (
            $metadata['story_style_preset']
            ?? 'editorial_brand_system'
        );

        try {
            $response = Http::withToken($this->apiKey())
                ->acceptJson()
                ->connectTimeout(10)
                ->timeout(90)
                ->post('https://api.openai.com/v1/responses', [
                    'model' => (string) config(
                        'social.openai.visual.intelligence_model',
                        config('social.openai.director.model', 'gpt-5.6'),
                    ),
                    'store' => false,
                    'reasoning' => ['effort' => 'low'],
                    'max_output_tokens' => 1400,
                    'instructions' => $this->instructions(),
                    'input' => [[
                        'role' => 'user',
                        'content' => [
                            [
                                'type' => 'input_text',
                                'text' => json_encode([
                                    'business_facts' => $businessFacts,
                                    'language' => $draft->language,
                                    'content_type' => $draft->content_type,
                                    'preferred_style' => $preferredStyle,
                                    'creative_direction' =>
                                        $metadata['creative_direction'] ?? [],
                                    'ai_design_skeleton' => (bool) ($metadata['ai_design_skeleton'] ?? false),
                                    'overlay_plan' => $overlayPlan,
                                    'canvas' => [
                                        'width' => $asset->width,
                                        'height' => $asset->height,
                                    ],
                                ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                            ],
                            [
                                'type' => 'input_image',
                                'image_url' => 'data:'.$asset->mime_type.';base64,'.base64_encode($bytes),
                            ],
                        ],
                    ]],
                    'text' => [
                        'format' => [
                            'type' => 'json_schema',
                            'name' => 'story_overlay_placement',
                            'strict' => true,
                            'schema' => $this->schema(),
                        ],
                    ],
                ]);

            if (! $response->successful()
                || $response->json('status') !== 'completed') {
                throw new RuntimeException(
                    $this->failure('Story placement analysis failed', $response),
                );
            }

            $decoded = json_decode(
                $this->outputText($response),
                true,
                512,
                JSON_THROW_ON_ERROR,
            );

            return $this->sanitize(
                is_array($decoded) ? $decoded : [],
                $asset,
            );
        } catch (Throwable $exception) {
            report($exception);

            return $this->fallback($asset);
        }
    }

    /** @return array<string,mixed> */
    private function schema(): array
    {
        $region = [
            'type' => 'object',
            'properties' => [
                'x' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 1000],
                'y' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 1000],
                'width' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 1000],
                'height' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 1000],
            ],
            'required' => ['x', 'y', 'width', 'height'],
            'additionalProperties' => false,
        ];

        return [
            'type' => 'object',
            'properties' => [
                'style_preset' => [
                    'type' => 'string',
                    'enum' => [
                        'floral_brand_system',
                        'editorial_brand_system',
                        'premium_floral_signature',
                        'premium_editorial_signature',
                    ],
                ],
                'headline_anchor' => [
                    'type' => 'string',
                    'enum' => ['top_left', 'top_center', 'top_right'],
                ],
                'headline_scale' => [
                    'type' => 'string',
                    'enum' => ['compact', 'standard'],
                ],
                'text_tone' => [
                    'type' => 'string',
                    'enum' => ['dark', 'light'],
                ],
                'support_position' => [
                    'type' => 'string',
                    'enum' => ['under_headline', 'hidden'],
                ],
                'cta_anchor' => [
                    'type' => 'string',
                    'enum' => ['bottom_center'],
                ],
                'subject_region' => $region,
                'negative_space_region' => $region,
                'cta_region' => $region,
                'handle_region' => $region,
                'rationale' => ['type' => 'string', 'maxLength' => 500],
            ],
            'required' => [
                'style_preset',
                'headline_anchor',
                'headline_scale',
                'text_tone',
                'support_position',
                'cta_anchor',
                'subject_region',
                'negative_space_region',
                'cta_region',
                'handle_region',
                'rationale',
            ],
            'additionalProperties' => false,
        ];
    }

    private function instructions(): string
    {
        return <<<'PROMPT'
You are an image-aware Instagram Story layout director.

Inspect the supplied finished 9:16 Story base image and choose where verified text overlays should be rendered.

Goals:
- Protect the real product/subject. Never place the headline over the important product, bouquet, face, or dense high-detail focal area.
- Prefer genuine negative space in the upper safe area. For premium floral/editorial images, prefer top_left when it is genuinely clean; otherwise top_right or top_center.
- The CTA remains bottom_center and must stay clear of the primary subject when possible.
- Choose compact headline scale when the selected language/script needs extra room, when the headline is long, or when the negative-space region is narrow.
- text_tone=dark when the chosen negative-space area is light enough for dark plum/charcoal typography; text_tone=light when that area is dark or visually heavy.
- support_position=under_headline only when there is enough clean area. Otherwise hide the support line rather than covering the subject.
- subject_region, negative_space_region, cta_region and handle_region use normalized 0-1000 coordinates across the image.
- When the asset is an AI Full Creative design skeleton, locate the actual blank CTA container/pill created by the image model. cta_region should describe the INNER text-safe rectangle of that blank CTA container, excluding any icon circle. If no clear container exists, return the lower safe centered fallback region.
- handle_region should describe the clean bottom area reserved for the exact account handle.
- preferred_style=floral_brand_system is appropriate for floral businesses and allows varied palettes/layouts. preferred_style=editorial_brand_system is the generic premium system. Legacy premium_floral_signature/premium_editorial_signature may still appear on older assets.
- When creative_direction is provided, respect its layout_family when choosing headline placement and negative space. left_aligned_editorial, asymmetric_right_subject, story_scene_caption, split_editorial, documentary_lower_third and bold_asymmetric should generally favor left/asymmetric placement when the image permits; centered_minimal should favor top_center. Do not force every Story back to the same top-left floral signature.
- creative_direction.palette_family and lighting_family describe intentional variation; placement should support that direction rather than normalize it away.
- Do not judge marketing claims or rewrite copy. This task is only visual placement/style selection.
- Keep top and bottom Instagram UI-safe zones clear.

Return only the structured placement analysis.
PROMPT;
    }

    /** @param array<string,mixed> $raw
     *  @return array<string,mixed>
     */
    private function sanitize(array $raw, SocialVisualAsset $asset): array
    {
        $metadata = is_array($asset->metadata) ? $asset->metadata : [];
        $style = in_array(
            $raw['style_preset'] ?? null,
            [
                'floral_brand_system',
                'editorial_brand_system',
                'premium_floral_signature',
                'premium_editorial_signature',
            ],
            true,
        )
            ? (string) $raw['style_preset']
            : (string) (
                $metadata['story_style_preset']
                ?? 'editorial_brand_system'
            );

        return [
            'style_preset' => $style,
            'headline_anchor' => in_array(
                $raw['headline_anchor'] ?? null,
                ['top_left', 'top_center', 'top_right'],
                true,
            ) ? (string) $raw['headline_anchor'] : (
                in_array(
                    (string) (
                        $metadata['creative_direction']['layout_family']
                        ?? ''
                    ),
                    [
                        'left_aligned_editorial',
                        'asymmetric_right_subject',
                        'story_scene_caption',
                        'documentary_lower_third',
                        'split_editorial',
                        'bold_asymmetric',
                    ],
                    true,
                )
                    ? 'top_left'
                    : 'top_center'
            ),
            'headline_scale' => in_array(
                $raw['headline_scale'] ?? null,
                ['compact', 'standard'],
                true,
            ) ? (string) $raw['headline_scale'] : 'compact',
            'text_tone' => in_array(
                $raw['text_tone'] ?? null,
                ['dark', 'light'],
                true,
            ) ? (string) $raw['text_tone'] : 'dark',
            'support_position' => in_array(
                $raw['support_position'] ?? null,
                ['under_headline', 'hidden'],
                true,
            ) ? (string) $raw['support_position'] : 'under_headline',
            'cta_anchor' => 'bottom_center',
            'subject_region' => $this->region($raw['subject_region'] ?? []),
            'negative_space_region' => $this->region($raw['negative_space_region'] ?? []),
            'cta_region' => $this->region($raw['cta_region'] ?? [
                'x' => 255, 'y' => 815, 'width' => 540, 'height' => 75,
            ]),
            'handle_region' => $this->region($raw['handle_region'] ?? [
                'x' => 280, 'y' => 930, 'width' => 440, 'height' => 45,
            ]),
            'creative_direction' =>
                is_array($metadata['creative_direction'] ?? null)
                    ? $metadata['creative_direction']
                    : [],
            'rationale' => mb_substr(
                trim((string) ($raw['rationale'] ?? '')),
                0,
                500,
            ),
        ];
    }

    /** @return array<string,mixed> */
    public function deterministic(
        SocialVisualAsset $asset,
    ): array {
        return $this->fallback($asset);
    }

    /** @return array<string,int> */
    private function region(mixed $value): array
    {
        $value = is_array($value) ? $value : [];

        return [
            'x' => max(0, min(1000, (int) ($value['x'] ?? 0))),
            'y' => max(0, min(1000, (int) ($value['y'] ?? 0))),
            'width' => max(0, min(1000, (int) ($value['width'] ?? 0))),
            'height' => max(0, min(1000, (int) ($value['height'] ?? 0))),
        ];
    }

    /** @return array<string,mixed> */
    private function fallback(SocialVisualAsset $asset): array
    {
        $metadata = is_array($asset->metadata) ? $asset->metadata : [];
        $style = (string) (
            $metadata['story_style_preset']
            ?? 'editorial_brand_system'
        );
        $direction = is_array($metadata['creative_direction'] ?? null)
            ? $metadata['creative_direction']
            : [];
        $layoutFamily = (string) (
            $direction['layout_family']
            ?? ''
        );
        $leftLayouts = [
            'left_aligned_editorial',
            'asymmetric_right_subject',
            'story_scene_caption',
            'documentary_lower_third',
            'split_editorial',
            'bold_asymmetric',
        ];

        return [
            'style_preset' => $style,
            'headline_anchor' => in_array(
                $layoutFamily,
                $leftLayouts,
                true,
            )
                ? 'top_left'
                : 'top_center',
            'headline_scale' => 'compact',
            'text_tone' => 'dark',
            'support_position' => 'under_headline',
            'cta_anchor' => 'bottom_center',
            'subject_region' => ['x' => 250, 'y' => 300, 'width' => 700, 'height' => 650],
            'negative_space_region' => ['x' => 50, 'y' => 70, 'width' => 500, 'height' => 300],
            'cta_region' => ['x' => 255, 'y' => 815, 'width' => 540, 'height' => 75],
            'handle_region' => ['x' => 280, 'y' => 930, 'width' => 440, 'height' => 45],
            'creative_direction' => $direction,
            'rationale' => 'Safe deterministic fallback placement.',
        ];
    }

    private function outputText(Response $response): string
    {
        foreach ($response->json('output', []) as $output) {
            if (! is_array($output)) {
                continue;
            }

            foreach ($output['content'] ?? [] as $part) {
                if (($part['type'] ?? null) === 'output_text'
                    && is_string($part['text'] ?? null)) {
                    return $part['text'];
                }
            }
        }

        throw new RuntimeException('Story placement analyzer returned no output.');
    }

    private function apiKey(): string
    {
        $key = config('social.openai.api_key');

        if (! is_string($key) || trim($key) === '') {
            throw new RuntimeException('OpenAI API key is not configured.');
        }

        return $key;
    }

    private function failure(string $prefix, Response $response): string
    {
        $parts = array_values(array_filter([
            $response->json('status'),
            $response->json('incomplete_details.reason'),
            $response->json('error.code'),
            $response->json('error.type'),
            is_string($response->json('error.message'))
                ? mb_substr((string) $response->json('error.message'), 0, 500)
                : null,
        ], static fn ($value): bool => is_string($value) && $value !== ''));

        return $prefix.' (HTTP '.$response->status()
            .($parts !== [] ? ' / '.implode(' / ', array_unique($parts)) : '')
            .').';
    }
}
