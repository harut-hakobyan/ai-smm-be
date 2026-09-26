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

final class BuildAiStoryDesignPlan
{
    /**
     * @param array<string,mixed> $overlayPlan
     * @return array<string,mixed>
     */
    public function build(
        Tenant $tenant,
        SocialVisualAsset $asset,
        array $overlayPlan,
    ): array {
        $asset->loadMissing('draft');

        if ($asset->tenant_id !== $tenant->id
            || $asset->purpose !== 'story_image'
            || $asset->asset_type !== 'image'
            || ! $asset->draft) {
            return $this->fallback($asset, $overlayPlan);
        }

        $disk = Storage::disk($asset->disk);
        if (! $disk->exists($asset->path)) {
            return $this->fallback($asset, $overlayPlan);
        }

        $bytes = $disk->get($asset->path);
        if (! is_string($bytes) || strlen($bytes) < 1024) {
            return $this->fallback($asset, $overlayPlan);
        }

        $draft = $asset->draft;
        $metadata = is_array($asset->metadata) ? $asset->metadata : [];
        $source = is_array($draft->source_snapshot)
            ? $draft->source_snapshot
            : [];
        $businessFacts = is_array($source['business_facts'] ?? null)
            ? $source['business_facts']
            : [];
        $stylePreset = (string) (
            $metadata['story_style_preset']
            ?? 'premium_editorial_signature'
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
                    'max_output_tokens' => 2200,
                    'instructions' => $this->instructions(),
                    'input' => [[
                        'role' => 'user',
                        'content' => [
                            [
                                'type' => 'input_text',
                                'text' => json_encode([
                                    'business_facts' => $businessFacts,
                                    'language' => $draft->language,
                                    'style_preset' => $stylePreset,
                                    'overlay_plan' => $overlayPlan,
                                    'visual_brief' => $draft->visual_brief,
                                    'canvas' => [
                                        'width' => 1024,
                                        'height' => 1824,
                                    ],
                                    'revision_feedback' =>
                                        $metadata['revision_feedback'] ?? [],
                                ], JSON_THROW_ON_ERROR
                                    | JSON_UNESCAPED_UNICODE
                                    | JSON_UNESCAPED_SLASHES),
                            ],
                            [
                                'type' => 'input_image',
                                'image_url' => 'data:'.
                                    $asset->mime_type.
                                    ';base64,'.
                                    base64_encode($bytes),
                            ],
                        ],
                    ]],
                    'text' => [
                        'format' => [
                            'type' => 'json_schema',
                            'name' => 'ai_story_design_plan',
                            'strict' => true,
                            'schema' => $this->schema(),
                        ],
                    ],
                ]);

            if (! $response->successful()
                || $response->json('status') !== 'completed') {
                throw new RuntimeException(
                    $this->failure(
                        'AI Story design planning failed',
                        $response,
                    ),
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
                $overlayPlan,
            );
        } catch (Throwable $exception) {
            report($exception);

            return $this->fallback($asset, $overlayPlan);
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
                'width' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000],
                'height' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000],
            ],
            'required' => ['x', 'y', 'width', 'height'],
            'additionalProperties' => false,
        ];

        $textBlock = [
            'type' => 'object',
            'properties' => [
                'region' => $region,
                'align' => [
                    'type' => 'string',
                    'enum' => ['left', 'center', 'right'],
                ],
                'font' => [
                    'type' => 'string',
                    'enum' => ['serif_bold', 'sans', 'sans_bold'],
                ],
                'preferred_size' => [
                    'type' => 'integer',
                    'minimum' => 14,
                    'maximum' => 64,
                ],
                'minimum_size' => [
                    'type' => 'integer',
                    'minimum' => 12,
                    'maximum' => 48,
                ],
                'color' => ['type' => 'string', 'maxLength' => 7],
            ],
            'required' => [
                'region',
                'align',
                'font',
                'preferred_size',
                'minimum_size',
                'color',
            ],
            'additionalProperties' => false,
        ];

        return [
            'type' => 'object',
            'properties' => [
                'layout_version' => [
                    'type' => 'string',
                    'enum' => ['ai_story_design_v1'],
                ],
                'headline' => $textBlock,
                'support' => [
                    'type' => 'object',
                    'properties' => [
                        'enabled' => ['type' => 'boolean'],
                        'region' => $region,
                        'align' => [
                            'type' => 'string',
                            'enum' => ['left', 'center', 'right'],
                        ],
                        'font' => [
                            'type' => 'string',
                            'enum' => ['serif_bold', 'sans', 'sans_bold'],
                        ],
                        'preferred_size' => [
                            'type' => 'integer',
                            'minimum' => 12,
                            'maximum' => 42,
                        ],
                        'minimum_size' => [
                            'type' => 'integer',
                            'minimum' => 10,
                            'maximum' => 36,
                        ],
                        'color' => ['type' => 'string', 'maxLength' => 7],
                    ],
                    'required' => [
                        'enabled',
                        'region',
                        'align',
                        'font',
                        'preferred_size',
                        'minimum_size',
                        'color',
                    ],
                    'additionalProperties' => false,
                ],
                'decoration' => [
                    'type' => 'object',
                    'properties' => [
                        'enabled' => ['type' => 'boolean'],
                        'type' => [
                            'type' => 'string',
                            'enum' => ['divider_heart', 'divider', 'none'],
                        ],
                        'x' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 1000],
                        'y' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 1000],
                        'width' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 1000],
                        'color' => ['type' => 'string', 'maxLength' => 7],
                    ],
                    'required' => [
                        'enabled',
                        'type',
                        'x',
                        'y',
                        'width',
                        'color',
                    ],
                    'additionalProperties' => false,
                ],
                'cta' => [
                    'type' => 'object',
                    'properties' => [
                        'enabled' => ['type' => 'boolean'],
                        'region' => $region,
                        'radius' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 500],
                        'fill_color' => ['type' => 'string', 'maxLength' => 7],
                        'text_color' => ['type' => 'string', 'maxLength' => 7],
                        'font' => [
                            'type' => 'string',
                            'enum' => ['serif_bold', 'sans', 'sans_bold'],
                        ],
                        'preferred_size' => [
                            'type' => 'integer',
                            'minimum' => 12,
                            'maximum' => 42,
                        ],
                        'minimum_size' => [
                            'type' => 'integer',
                            'minimum' => 10,
                            'maximum' => 36,
                        ],
                        'icon' => [
                            'type' => 'string',
                            'enum' => ['paper_plane', 'arrow', 'none'],
                        ],
                        'icon_side' => [
                            'type' => 'string',
                            'enum' => ['left', 'right', 'none'],
                        ],
                        'icon_fill_color' => ['type' => 'string', 'maxLength' => 7],
                        'icon_color' => ['type' => 'string', 'maxLength' => 7],
                    ],
                    'required' => [
                        'enabled',
                        'region',
                        'radius',
                        'fill_color',
                        'text_color',
                        'font',
                        'preferred_size',
                        'minimum_size',
                        'icon',
                        'icon_side',
                        'icon_fill_color',
                        'icon_color',
                    ],
                    'additionalProperties' => false,
                ],
                'handle' => [
                    'type' => 'object',
                    'properties' => [
                        'enabled' => ['type' => 'boolean'],
                        'region' => $region,
                        'align' => [
                            'type' => 'string',
                            'enum' => ['left', 'center', 'right'],
                        ],
                        'font' => [
                            'type' => 'string',
                            'enum' => ['sans', 'sans_bold'],
                        ],
                        'preferred_size' => [
                            'type' => 'integer',
                            'minimum' => 10,
                            'maximum' => 32,
                        ],
                        'minimum_size' => [
                            'type' => 'integer',
                            'minimum' => 8,
                            'maximum' => 26,
                        ],
                        'color' => ['type' => 'string', 'maxLength' => 7],
                    ],
                    'required' => [
                        'enabled',
                        'region',
                        'align',
                        'font',
                        'preferred_size',
                        'minimum_size',
                        'color',
                    ],
                    'additionalProperties' => false,
                ],
                'poll' => [
                    'type' => 'object',
                    'properties' => [
                        'enabled' => ['type' => 'boolean'],
                        'region' => $region,
                        'radius' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 500],
                        'fill_color' => ['type' => 'string', 'maxLength' => 7],
                        'question_color' => ['type' => 'string', 'maxLength' => 7],
                        'option_fill_left' => ['type' => 'string', 'maxLength' => 7],
                        'option_fill_right' => ['type' => 'string', 'maxLength' => 7],
                        'option_text_color' => ['type' => 'string', 'maxLength' => 7],
                    ],
                    'required' => [
                        'enabled',
                        'region',
                        'radius',
                        'fill_color',
                        'question_color',
                        'option_fill_left',
                        'option_fill_right',
                        'option_text_color',
                    ],
                    'additionalProperties' => false,
                ],
                'rationale' => ['type' => 'string', 'maxLength' => 700],
            ],
            'required' => [
                'layout_version',
                'headline',
                'support',
                'decoration',
                'cta',
                'handle',
                'poll',
                'rationale',
            ],
            'additionalProperties' => false,
        ];
    }

    private function instructions(): string
    {
        return <<<'PROMPT'
You are the Design Director for a production Instagram Story renderer.

You are looking at the FINAL premium background photograph. You are NOT generating pixels. Return only a structured design plan that a deterministic GD/FreeType renderer will execute.

Primary goals:
- Preserve the product/subject as the hero.
- Use real negative space in the supplied background; never place text or UI over the important bouquet/product/face.
- Produce a premium designer-like hierarchy appropriate to the supplied brand/style preset.
- All coordinates are normalized 0-1000 across the 9:16 canvas.
- Keep important content inside safe zones: roughly y=70..930.
- Keep every region fully inside the canvas.
- Headline should usually occupy the upper negative-space region and have enough width for the supplied exact copy.
- Support text should be enabled only when it improves the layout and there is genuinely enough clean space.
- CTA should be in the lower safe area, visually balanced with the background, and must not cover the product.
- Handle should be subtle near the bottom safe area.
- The design renderer can draw only these UI primitives: typography, rounded CTA pill, paper-plane/arrow icon, divider line, outlined heart, and a simple poll card.
- Choose colors that fit the background and maintain readable contrast.
- For premium_floral_signature prefer refined blush, muted mauve, cream, warm taupe and dark plum where compatible with the image.
- For Armenian or other scripts with wider glyph metrics, reserve more width and prefer slightly smaller type rather than cramped text.
- Do not invent or rewrite public-facing copy. The overlay_plan text is fixed content used only to estimate layout.
- Do not request effects the deterministic renderer cannot draw.
- If template is minimal_premium, CTA may be disabled when not needed.
- If template is poll_cta, enable poll and leave enough lower-mid space for it.
- If template is headline_cta, CTA should normally be enabled.

Return only the requested structured plan.
PROMPT;
    }

    /**
     * @param array<string,mixed> $raw
     * @param array<string,mixed> $overlayPlan
     * @return array<string,mixed>
     */
    private function sanitize(
        array $raw,
        SocialVisualAsset $asset,
        array $overlayPlan,
    ): array {
        $style = (string) (
            (is_array($asset->metadata)
                ? ($asset->metadata['story_style_preset'] ?? null)
                : null)
            ?? 'premium_editorial_signature'
        );

        $fallback = $this->fallback($asset, $overlayPlan);

        return [
            'layout_version' => 'ai_story_design_v1',
            'headline' => $this->textBlock(
                $raw['headline'] ?? [],
                $fallback['headline'],
                14,
                64,
            ),
            'support' => [
                'enabled' => (bool) ($raw['support']['enabled']
                    ?? $fallback['support']['enabled']),
                ...$this->textBlock(
                    $raw['support'] ?? [],
                    $fallback['support'],
                    10,
                    42,
                ),
            ],
            'decoration' => [
                'enabled' => (bool) ($raw['decoration']['enabled']
                    ?? $fallback['decoration']['enabled']),
                'type' => in_array(
                    $raw['decoration']['type'] ?? null,
                    ['divider_heart', 'divider', 'none'],
                    true,
                )
                    ? (string) $raw['decoration']['type']
                    : (string) $fallback['decoration']['type'],
                'x' => $this->int(
                    $raw['decoration']['x'] ?? null,
                    $fallback['decoration']['x'],
                    0,
                    1000,
                ),
                'y' => $this->int(
                    $raw['decoration']['y'] ?? null,
                    $fallback['decoration']['y'],
                    0,
                    1000,
                ),
                'width' => $this->int(
                    $raw['decoration']['width'] ?? null,
                    $fallback['decoration']['width'],
                    0,
                    1000,
                ),
                'color' => $this->hex(
                    $raw['decoration']['color'] ?? null,
                    $fallback['decoration']['color'],
                ),
            ],
            'cta' => [
                'enabled' => (bool) ($raw['cta']['enabled']
                    ?? $fallback['cta']['enabled']),
                'region' => $this->region(
                    $raw['cta']['region'] ?? [],
                    $fallback['cta']['region'],
                ),
                'radius' => $this->int(
                    $raw['cta']['radius'] ?? null,
                    $fallback['cta']['radius'],
                    0,
                    500,
                ),
                'fill_color' => $this->hex(
                    $raw['cta']['fill_color'] ?? null,
                    $fallback['cta']['fill_color'],
                ),
                'text_color' => $this->hex(
                    $raw['cta']['text_color'] ?? null,
                    $fallback['cta']['text_color'],
                ),
                'font' => $this->font(
                    $raw['cta']['font'] ?? null,
                    $fallback['cta']['font'],
                ),
                'preferred_size' => $this->int(
                    $raw['cta']['preferred_size'] ?? null,
                    $fallback['cta']['preferred_size'],
                    12,
                    42,
                ),
                'minimum_size' => $this->int(
                    $raw['cta']['minimum_size'] ?? null,
                    $fallback['cta']['minimum_size'],
                    10,
                    36,
                ),
                'icon' => in_array(
                    $raw['cta']['icon'] ?? null,
                    ['paper_plane', 'arrow', 'none'],
                    true,
                )
                    ? (string) $raw['cta']['icon']
                    : (string) $fallback['cta']['icon'],
                'icon_side' => in_array(
                    $raw['cta']['icon_side'] ?? null,
                    ['left', 'right', 'none'],
                    true,
                )
                    ? (string) $raw['cta']['icon_side']
                    : (string) $fallback['cta']['icon_side'],
                'icon_fill_color' => $this->hex(
                    $raw['cta']['icon_fill_color'] ?? null,
                    $fallback['cta']['icon_fill_color'],
                ),
                'icon_color' => $this->hex(
                    $raw['cta']['icon_color'] ?? null,
                    $fallback['cta']['icon_color'],
                ),
            ],
            'handle' => [
                'enabled' => (bool) ($raw['handle']['enabled']
                    ?? $fallback['handle']['enabled']),
                'region' => $this->region(
                    $raw['handle']['region'] ?? [],
                    $fallback['handle']['region'],
                ),
                'align' => $this->align(
                    $raw['handle']['align'] ?? null,
                    $fallback['handle']['align'],
                ),
                'font' => in_array(
                    $raw['handle']['font'] ?? null,
                    ['sans', 'sans_bold'],
                    true,
                )
                    ? (string) $raw['handle']['font']
                    : (string) $fallback['handle']['font'],
                'preferred_size' => $this->int(
                    $raw['handle']['preferred_size'] ?? null,
                    $fallback['handle']['preferred_size'],
                    10,
                    32,
                ),
                'minimum_size' => $this->int(
                    $raw['handle']['minimum_size'] ?? null,
                    $fallback['handle']['minimum_size'],
                    8,
                    26,
                ),
                'color' => $this->hex(
                    $raw['handle']['color'] ?? null,
                    $fallback['handle']['color'],
                ),
            ],
            'poll' => [
                'enabled' => (bool) ($raw['poll']['enabled']
                    ?? $fallback['poll']['enabled']),
                'region' => $this->region(
                    $raw['poll']['region'] ?? [],
                    $fallback['poll']['region'],
                ),
                'radius' => $this->int(
                    $raw['poll']['radius'] ?? null,
                    $fallback['poll']['radius'],
                    0,
                    500,
                ),
                'fill_color' => $this->hex(
                    $raw['poll']['fill_color'] ?? null,
                    $fallback['poll']['fill_color'],
                ),
                'question_color' => $this->hex(
                    $raw['poll']['question_color'] ?? null,
                    $fallback['poll']['question_color'],
                ),
                'option_fill_left' => $this->hex(
                    $raw['poll']['option_fill_left'] ?? null,
                    $fallback['poll']['option_fill_left'],
                ),
                'option_fill_right' => $this->hex(
                    $raw['poll']['option_fill_right'] ?? null,
                    $fallback['poll']['option_fill_right'],
                ),
                'option_text_color' => $this->hex(
                    $raw['poll']['option_text_color'] ?? null,
                    $fallback['poll']['option_text_color'],
                ),
            ],
            'rationale' => mb_substr(
                trim((string) ($raw['rationale']
                    ?? 'AI design plan sanitized for deterministic rendering.')),
                0,
                700,
            ),
            'style_preset' => $style,
        ];
    }

    /**
     * @param array<string,mixed> $raw
     * @param array<string,mixed> $fallback
     * @return array<string,mixed>
     */
    private function textBlock(
        array $raw,
        array $fallback,
        int $minSize,
        int $maxSize,
    ): array {
        $preferred = $this->int(
            $raw['preferred_size'] ?? null,
            $fallback['preferred_size'],
            $minSize,
            $maxSize,
        );
        $minimum = $this->int(
            $raw['minimum_size'] ?? null,
            $fallback['minimum_size'],
            max(8, $minSize - 2),
            min(48, $maxSize),
        );

        if ($minimum > $preferred) {
            $minimum = $preferred;
        }

        return [
            'region' => $this->region(
                $raw['region'] ?? [],
                $fallback['region'],
            ),
            'align' => $this->align(
                $raw['align'] ?? null,
                $fallback['align'],
            ),
            'font' => $this->font(
                $raw['font'] ?? null,
                $fallback['font'],
            ),
            'preferred_size' => $preferred,
            'minimum_size' => $minimum,
            'color' => $this->hex(
                $raw['color'] ?? null,
                $fallback['color'],
            ),
        ];
    }

    /**
     * @param array<string,mixed> $overlayPlan
     * @return array<string,mixed>
     */
    private function fallback(
        SocialVisualAsset $asset,
        array $overlayPlan,
    ): array {
        $metadata = is_array($asset->metadata) ? $asset->metadata : [];
        $style = (string) (
            $metadata['story_style_preset']
            ?? 'premium_editorial_signature'
        );
        $floral = $style === 'premium_floral_signature';
        $poll = ($overlayPlan['template'] ?? null) === 'poll_cta';
        $hasCta = in_array(
            $overlayPlan['template'] ?? null,
            ['headline_cta', 'poll_cta'],
            true,
        );

        return [
            'layout_version' => 'ai_story_design_v1',
            'headline' => [
                'region' => ['x' => 90, 'y' => 80, 'width' => 820, 'height' => 230],
                'align' => 'center',
                'font' => 'serif_bold',
                'preferred_size' => 48,
                'minimum_size' => 28,
                'color' => $floral ? '#8B4E54' : '#413B3C',
            ],
            'support' => [
                'enabled' => trim((string) ($overlayPlan['subheadline'] ?? '')) !== '',
                'region' => ['x' => 150, 'y' => 300, 'width' => 700, 'height' => 120],
                'align' => 'center',
                'font' => 'sans',
                'preferred_size' => 25,
                'minimum_size' => 16,
                'color' => $floral ? '#5A4A4D' : '#413B3C',
            ],
            'decoration' => [
                'enabled' => true,
                'type' => $floral ? 'divider_heart' : 'divider',
                'x' => 200,
                'y' => 270,
                'width' => 600,
                'color' => $floral ? '#D8A1A0' : '#BCA58F',
            ],
            'cta' => [
                'enabled' => $hasCta,
                'region' => ['x' => 180, 'y' => 815, 'width' => 640, 'height' => 80],
                'radius' => 48,
                'fill_color' => $floral ? '#DDA9A1' : '#DCCDBF',
                'text_color' => $floral ? '#5A3E46' : '#3F3937',
                'font' => 'sans',
                'preferred_size' => 26,
                'minimum_size' => 16,
                'icon' => 'paper_plane',
                'icon_side' => 'left',
                'icon_fill_color' => $floral ? '#B96F68' : '#957A66',
                'icon_color' => '#FFF9F6',
            ],
            'handle' => [
                'enabled' => trim((string) ($overlayPlan['handle'] ?? '')) !== '',
                'region' => ['x' => 250, 'y' => 910, 'width' => 500, 'height' => 45],
                'align' => 'center',
                'font' => 'sans',
                'preferred_size' => 19,
                'minimum_size' => 13,
                'color' => $floral ? '#5A3E46' : '#4A4442',
            ],
            'poll' => [
                'enabled' => $poll,
                'region' => ['x' => 150, 'y' => 650, 'width' => 700, 'height' => 150],
                'radius' => 28,
                'fill_color' => '#FFF8F3',
                'question_color' => $floral ? '#5A3E46' : '#413B3C',
                'option_fill_left' => $floral ? '#EAB9BC' : '#D7C3B2',
                'option_fill_right' => '#F3E4DE',
                'option_text_color' => $floral ? '#5A3E46' : '#413B3C',
            ],
            'rationale' => 'Safe deterministic design fallback.',
            'style_preset' => $style,
        ];
    }

    /**
     * @param array<string,mixed> $raw
     * @param array{x:int,y:int,width:int,height:int} $fallback
     * @return array{x:int,y:int,width:int,height:int}
     */
    private function region(array $raw, array $fallback): array
    {
        $x = $this->int($raw['x'] ?? null, $fallback['x'], 0, 999);
        $y = $this->int($raw['y'] ?? null, $fallback['y'], 0, 999);
        $width = $this->int(
            $raw['width'] ?? null,
            $fallback['width'],
            1,
            1000 - $x,
        );
        $height = $this->int(
            $raw['height'] ?? null,
            $fallback['height'],
            1,
            1000 - $y,
        );

        return [
            'x' => $x,
            'y' => $y,
            'width' => $width,
            'height' => $height,
        ];
    }

    private function font(mixed $value, string $fallback): string
    {
        return in_array(
            $value,
            ['serif_bold', 'sans', 'sans_bold'],
            true,
        )
            ? (string) $value
            : $fallback;
    }

    private function align(mixed $value, string $fallback): string
    {
        return in_array($value, ['left', 'center', 'right'], true)
            ? (string) $value
            : $fallback;
    }

    private function hex(mixed $value, string $fallback): string
    {
        return is_string($value)
            && preg_match('/^#[0-9A-Fa-f]{6}$/', $value) === 1
                ? strtoupper($value)
                : strtoupper($fallback);
    }

    private function int(
        mixed $value,
        int $fallback,
        int $min,
        int $max,
    ): int {
        $number = is_numeric($value) ? (int) $value : $fallback;

        return max($min, min($max, $number));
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

        throw new RuntimeException(
            'AI Story design planner returned no output.',
        );
    }

    private function apiKey(): string
    {
        $key = config('social.openai.api_key');

        if (! is_string($key) || trim($key) === '') {
            throw new RuntimeException(
                'OpenAI API key is not configured.',
            );
        }

        return $key;
    }

    private function failure(
        string $prefix,
        Response $response,
    ): string {
        $message = $response->json('error.message');

        return $prefix.' (HTTP '.$response->status().')'
            .(is_string($message) && $message !== ''
                ? ': '.mb_substr($message, 0, 700)
                : '.');
    }
}
