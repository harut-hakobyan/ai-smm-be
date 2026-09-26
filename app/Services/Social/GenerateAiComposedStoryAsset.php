<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialVisualAsset;
use App\Models\Tenant;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class GenerateAiComposedStoryAsset
{
    public function __construct(
        private readonly BuildStoryOverlayPlan $overlayPlanner,
        private readonly GenerateVisualImage $imageGenerator,
    ) {}

    public function generate(
        Tenant $tenant,
        SocialVisualAsset $baseAsset,
        string $overlayMode = 'auto',
    ): SocialVisualAsset {
        if ($baseAsset->tenant_id !== $tenant->id
            || $baseAsset->purpose !== 'story_image'
            || $baseAsset->asset_type !== 'image') {
            throw new RuntimeException(
                'AI Full Creative requires a tenant-owned Image Story asset.',
            );
        }

        $baseAsset->loadMissing(['draft', 'generationRun']);
        $draft = $baseAsset->draft;

        if (! $draft || $draft->content_type !== 'story') {
            throw new RuntimeException(
                'AI Full Creative requires an approved Image Story draft.',
            );
        }

        $disk = Storage::disk($baseAsset->disk);
        if (! $disk->exists($baseAsset->path)) {
            throw new RuntimeException(
                'AI Full Creative base Story image is missing.',
            );
        }

        $bytes = $disk->get($baseAsset->path);
        if (! is_string($bytes) || strlen($bytes) < 1024) {
            throw new RuntimeException(
                'AI Full Creative base Story image is unreadable.',
            );
        }

        $metadata = is_array($baseAsset->metadata)
            ? $baseAsset->metadata
            : [];
        $plan = $this->overlayPlanner->build(
            $tenant,
            $baseAsset,
            $overlayMode,
            false,
        );
        $stylePreset = (string) (
            $metadata['story_style_preset']
            ?? 'editorial_brand_system'
        );
        $creativeDirection = is_array(
            $metadata['creative_direction'] ?? null,
        )
            ? $metadata['creative_direction']
            : [];
        $prompt = $this->prompt(
            $draft->language,
            $draft->visual_brief,
            $draft->angle,
            $draft->target_audience,
            $plan,
            $stylePreset,
            $creativeDirection,
            is_array($metadata['revision_feedback'] ?? null)
                ? $metadata['revision_feedback']
                : [],
        );

        $selection = $this->imageGenerator->selection(
            $baseAsset->generationRun,
        );
        $provider = $selection['provider'];
        $model = $selection['model'];
        $quality = (string) config(
            'social.openai.visual.ai_full_creative_quality',
            config('social.openai.visual.quality', 'medium'),
        );

        $generated = $this->imageGenerator->generate(
            $provider,
            $model,
            $prompt,
            '1024x1824',
            $quality,
            (int) $tenant->id,
            [[
                'bytes' => $bytes,
                'mime_type' => $baseAsset->mime_type,
                'filename' => 'story-base.'.match ($baseAsset->mime_type) {
                    'image/png' => 'png',
                    'image/webp' => 'webp',
                    default => 'jpg',
                },
            ]],
        );

        $rendered = $generated['bytes'];

        $info = @getimagesizefromstring($rendered);
        if (! is_array($info)
            || ($info[0] ?? 0) < 1
            || ($info[1] ?? 0) < 1) {
            throw new RuntimeException(
                'AI Full Creative returned an unreadable image.',
            );
        }

        $groupUuid = is_string($baseAsset->asset_group_uuid)
            && $baseAsset->asset_group_uuid !== ''
                ? $baseAsset->asset_group_uuid
                : (string) Str::uuid();
        $version = (int) SocialVisualAsset::query()
            ->where('tenant_id', $tenant->id)
            ->where('asset_group_uuid', $groupUuid)
            ->max('version') + 1;
        $path = sprintf(
            'tenants/%d/visuals/%s/v%d.jpg',
            $tenant->id,
            $groupUuid,
            $version,
        );

        $targetDisk = Storage::disk('local');
        if (! $targetDisk->put($path, $rendered)) {
            throw new RuntimeException(
                'Unable to persist AI Full Creative Story image.',
            );
        }

        try {
            $asset = SocialVisualAsset::query()->create([
                'tenant_id' => $tenant->id,
                'visual_generation_run_id' =>
                    $baseAsset->visual_generation_run_id,
                'calendar_item_id' => $baseAsset->calendar_item_id,
                'social_content_draft_id' =>
                    $baseAsset->social_content_draft_id,
                'asset_group_uuid' => $groupUuid,
                'supersedes_asset_id' => $baseAsset->id,
                'version' => $version,
                'status' => 'generated',
                'asset_type' => 'image',
                'purpose' => 'story_image',
                'disk' => 'local',
                'path' => $path,
                'mime_type' => 'image/jpeg',
                'width' => (int) $info[0],
                'height' => (int) $info[1],
                'bytes' => strlen($rendered),
                'model' => mb_substr((string) $generated['model'], 0, 100),
                'prompt_hash' => hash('sha256', $prompt),
                'metadata' => [
                    ...$metadata,
                    'origin' => 'ai_full_creative',
                    'ai_generated' => true,
                    'ai_modified' => true,
                    'critic_required' => true,
                    'story_visual_mode' => 'ai_full_creative',
                    'story_rendering_mode' => 'ai_full_creative',
                    'final_render_provider' =>
                        $generated['provider'].'_ai_full_creative',
                    'ai_full_creative' => true,
                    'ai_design_background' => false,
                    'ai_design_skeleton' => false,
                    'ai_full_creative_quality' => $quality,
                    'image_generation_provider' => $generated['provider'],
                    'image_generation_model' => $generated['model'],
                    'image_generation_metadata' =>
                        $generated['provider_metadata'] ?? [],
                    'ai_full_creative_base_asset_id' => $baseAsset->id,
                    'overlay_mode' => $overlayMode,
                    'overlay_rendered' => true,
                    'overlay_renderer' => 'ai_image_model',
                    'overlay_plan' => $plan,
                    'story_style_preset' => $stylePreset,
                    'creative_direction' => $creativeDirection,
                    'text_policy' => 'ai_composed_overlay',
                    'ai_design_text_applied' => true,
                    'ai_design_plan_applied' => false,
                    'story_safe_zones' => [
                        'top_reserved_px' => 105,
                        'bottom_reserved_px' => 70,
                    ],
                    'publishing_allowed' => false,
                    'shadow_mode' => true,
                    'revised_prompt' =>
                        $generated['revised_prompt'] ?? null,
                ],
                'generated_at' => now(),
            ]);

            return $asset->refresh();
        } catch (Throwable $exception) {
            $targetDisk->delete($path);
            throw $exception;
        }
    }

    /**
     * @param array<string,mixed> $plan
     * @param array<string,mixed> $revisionFeedback
     */
    private function prompt(
        string $language,
        ?string $visualBrief,
        ?string $angle,
        ?string $targetAudience,
        array $plan,
        string $stylePreset,
        array $creativeDirection,
        array $revisionFeedback,
    ): string {
        $headline = trim((string) ($plan['headline'] ?? ''));
        $subheadline = trim((string) ($plan['subheadline'] ?? ''));
        $cta = trim((string) ($plan['cta'] ?? ''));
        $handle = trim((string) ($plan['handle'] ?? ''));
        $eyebrow = trim((string) ($plan['eyebrow'] ?? ''));
        $pollQuestion = trim((string) ($plan['poll_question'] ?? ''));
        $pollOptions = is_array($plan['poll_options'] ?? null)
            ? array_values(array_filter(
                $plan['poll_options'],
                static fn ($value): bool =>
                    is_string($value) && trim($value) !== '',
            ))
            : [];

        $floralBrand = in_array(
            $stylePreset,
            ['floral_brand_system', 'premium_floral_signature'],
            true,
        );
        $style = $floralBrand
            ? [
                'Brand system: premium florist. Keep the real bouquet/product as the hero and preserve recognizable flower types, dominant colors, wrapping and product identity.',
                'Do NOT force a single blush/cream template. Follow the per-Story creative direction even when it calls for darker, brighter, macro, documentary, minimal, lifestyle or bolder styling.',
                'Brand consistency comes from realism, restraint, premium product presentation and excellent typography rather than repeating one palette, crop or lighting setup.',
            ]
            : [
                'Brand system: premium editorial creative. Keep the real subject/product recognizable and brand-appropriate.',
                'Follow the per-Story creative direction instead of reverting to a generic repeated template.',
            ];

        $direction = [
            'PER-STORY CREATIVE DIRECTION:',
            'Style family: '.(string) ($creativeDirection['style_family'] ?? 'editorial'),
            'Composition family: '.(string) ($creativeDirection['composition_family'] ?? 'balanced'),
            'Palette family: '.(string) ($creativeDirection['palette_family'] ?? 'source_driven'),
            'Lighting family: '.(string) ($creativeDirection['lighting_family'] ?? 'natural'),
            'Layout family: '.(string) ($creativeDirection['layout_family'] ?? 'editorial'),
            'Art direction: '.(string) ($creativeDirection['art_direction'] ?? ''),
            'Recent styles intentionally avoided: '.implode(
                ', ',
                array_values(array_filter(
                    is_array($creativeDirection['recently_avoided'] ?? null)
                        ? $creativeDirection['recently_avoided']
                        : [],
                    static fn ($value): bool =>
                        is_string($value) && $value !== '',
                )),
            ),
            'Make the result materially distinct from recent Stories while preserving brand identity and source-product truth.',
        ];

        $copy = array_values(array_filter([
            $eyebrow !== '' ? 'EYEBROW: '.$eyebrow : null,
            $headline !== '' ? 'HEADLINE: '.$headline : null,
            $subheadline !== '' ? 'SUPPORT: '.$subheadline : null,
            $cta !== '' ? 'CTA: '.$cta : null,
            $handle !== '' ? 'HANDLE: '.$handle : null,
            $pollQuestion !== '' ? 'POLL QUESTION: '.$pollQuestion : null,
            ...array_map(
                static fn (string $option, int $index): string =>
                    'POLL OPTION '.($index + 1).': '.trim($option),
                $pollOptions,
                array_keys($pollOptions),
            ),
        ]));

        $textRules = [
            'AI FULL CREATIVE MODE: create the FINAL finished Instagram Story in one image. Do not leave typography for a later renderer.',
            'Render every non-empty requested text field below visibly and exactly once, verbatim. Preserve Unicode characters, punctuation, capitalization, spacing, @handles and Armenian letters exactly as supplied.',
            'Do not translate, paraphrase, shorten, autocorrect, invent or replace any requested wording.',
            'Do not add any extra readable text, fake glyphs, prices, discounts, claims, watermarks, logos or usernames that are not explicitly supplied below.',
            'Treat text placement as part of the art direction: choose natural negative space, clear hierarchy, strong contrast and balanced spacing. Never place copy across the main bouquet/product/face/focal subject.',
            'Respect Instagram Story UI safe zones: keep important text away from the extreme top and bottom edges.',
            'The CTA may be designed as an integrated elegant button/pill/card only when CTA copy is present. It must look native to the overall creative, not like a pasted system overlay.',
            'If Armenian text is supplied, render proper Armenian script. Do not imitate Armenian with Latin/Cyrillic lookalikes or pseudo-letters.',
        ];

        return implode("\n", [
            'Transform the supplied 9:16 reference into one premium, fully composed Instagram Story.',
            'Output: one vertical 1024x1824 FINAL creative containing both the visual design and all requested typography. No later GD/FFmpeg/local text overlay will be applied.',
            ...$style,
            ...$direction,
            ...$textRules,
            'CONTENT LANGUAGE: '.$language,
            'EXACT COPY TO RENDER:',
            ...($copy !== [] ? $copy : ['NO VISIBLE COPY REQUESTED.']),
            'Creative angle: '.mb_substr(trim((string) $angle), 0, 800),
            'Target audience: '.mb_substr(
                trim((string) $targetAudience),
                0,
                500,
            ),
            'Approved visual brief: '.mb_substr(
                trim((string) $visualBrief),
                0,
                1400,
            ),
            $revisionFeedback !== []
                ? 'Visual Critic revision feedback from the previous attempt. Correct these issues while keeping the exact requested copy unchanged: '.
                    json_encode(
                        $revisionFeedback,
                        JSON_UNESCAPED_UNICODE
                        | JSON_UNESCAPED_SLASHES,
                    )
                : '',
            'Preserve realism and product truth. The final result should look intentionally art-directed, not like a photograph with text pasted on afterward.',
        ]);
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
                ? ': '.mb_substr($message, 0, 800)
                : '.');
    }
}
