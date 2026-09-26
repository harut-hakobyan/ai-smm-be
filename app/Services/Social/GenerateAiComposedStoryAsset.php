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

        $baseAsset->loadMissing('draft');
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
        );
        $stylePreset = (string) (
            $metadata['story_style_preset']
            ?? 'premium_editorial_signature'
        );
        $prompt = $this->prompt(
            $draft->language,
            $draft->visual_brief,
            $draft->angle,
            $draft->target_audience,
            $plan,
            $stylePreset,
            is_array($metadata['revision_feedback'] ?? null)
                ? $metadata['revision_feedback']
                : [],
        );

        $model = (string) config(
            'social.openai.visual.image_model',
            'gpt-image-2.5-sunburst',
        );
        $quality = (string) config(
            'social.openai.visual.ai_full_creative_quality',
            config('social.openai.visual.quality', 'medium'),
        );

        $response = Http::withToken($this->apiKey())
            ->acceptJson()
            ->connectTimeout(10)
            ->timeout(300)
            ->attach(
                'image[]',
                $bytes,
                'story-base.'.match ($baseAsset->mime_type) {
                    'image/png' => 'png',
                    'image/webp' => 'webp',
                    default => 'jpg',
                },
            )
            ->post('https://api.openai.com/v1/images/edits', [
                'model' => $model,
                'prompt' => $prompt,
                'size' => '1024x1824',
                'quality' => $quality,
                'background' => 'opaque',
                'output_format' => 'jpeg',
                'output_compression' => 92,
                'user' => 'tenant-'.$tenant->id,
            ]);

        if (! $response->successful()) {
            throw new RuntimeException($this->failure(
                'AI Full Creative Story generation failed',
                $response,
            ));
        }

        $encoded = $response->json('data.0.b64_json');
        if (! is_string($encoded) || $encoded === '') {
            throw new RuntimeException(
                'AI Full Creative returned no image bytes.',
            );
        }

        $rendered = base64_decode($encoded, true);
        if (! is_string($rendered) || strlen($rendered) < 1024) {
            throw new RuntimeException(
                'AI Full Creative returned invalid image bytes.',
            );
        }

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
            return SocialVisualAsset::query()->create([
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
                'model' => mb_substr($model, 0, 100),
                'prompt_hash' => hash('sha256', $prompt),
                'metadata' => [
                    ...$metadata,
                    'origin' => 'ai_full_creative',
                    'story_rendering_mode' => 'ai_full_creative',
                    'final_render_provider' => 'openai_image',
                    'ai_full_creative' => true,
                    'ai_full_creative_quality' => $quality,
                    'ai_full_creative_base_asset_id' => $baseAsset->id,
                    'overlay_mode' => $overlayMode,
                    'overlay_rendered' => true,
                    'overlay_plan' => $plan,
                    'story_style_preset' => $stylePreset,
                    'text_policy' => 'ai_composed_overlay',
                    'publishing_allowed' => false,
                    'shadow_mode' => true,
                    'revised_prompt' =>
                        $response->json('data.0.revised_prompt'),
                ],
                'generated_at' => now(),
            ]);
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
        array $revisionFeedback,
    ): string {
        $headline = trim((string) ($plan['headline'] ?? ''));
        $subheadline = trim((string) ($plan['subheadline'] ?? ''));
        $cta = trim((string) ($plan['cta'] ?? ''));
        $handle = trim((string) ($plan['handle'] ?? ''));
        $eyebrow = trim((string) ($plan['eyebrow'] ?? ''));
        $pollQuestion = trim((string) ($plan['poll_question'] ?? ''));
        $pollOptions = is_array($plan['poll_options'] ?? null)
            ? array_values($plan['poll_options'])
            : [];

        $style = $stylePreset === 'premium_floral_signature'
            ? [
                'Art direction: premium luxury florist Instagram Story.',
                'Keep the real bouquet/product as the hero. Preserve the recognizable arrangement, flower types, dominant colors, wrapping and product identity from the supplied reference image.',
                'Use warm natural window light, blush/cream/beige tones, soft editorial shadows, elegant negative space, refined depth and premium florist campaign styling.',
                'Typography direction: elegant high-fashion/editorial serif headline with clean supporting typography. Avoid heavy gray caption boxes, meme styling, generic stickers, hard rectangles or clutter.',
                'Use a subtle decorative divider/accent near the headline when it improves balance.',
                'CTA direction: premium rounded blush/cream pill with a small tasteful message/paper-plane style icon, visually integrated into the design.',
                'Handle direction: subtle and centered near the bottom safe area.',
            ]
            : [
                'Art direction: premium editorial Instagram Story.',
                'Keep the real subject/product as the hero and preserve its identity from the supplied reference image.',
                'Use refined negative space, elegant typography, restrained color accents and a polished premium campaign look.',
                'CTA direction: integrated rounded premium pill rather than a generic caption box.',
            ];

        $copyRules = [
            'IMPORTANT: This image is the FINAL FINISHED STORY CREATIVE. Render the requested text directly into the image as part of the design.',
            'Do not leave placeholder text. Do not invent additional public-facing claims, prices, discounts, urgency, links, awards or delivery promises.',
            'Render each supplied text element exactly as written when it is non-empty. Do not translate, paraphrase, shorten, add words, change punctuation, or substitute pseudo-letters.',
            'The visible text must be correctly spelled and legible. For Armenian, render real Armenian Unicode glyphs naturally and cleanly, not Latin lookalikes or invented characters.',
            'If the exact text cannot fit at the initial size, adjust typography size, line breaks and whitespace while keeping every word intact.',
            'Do not place important text over the bouquet/product focal area.',
            'Respect Instagram Story top and bottom UI safe zones.',
        ];

        $copy = [
            'Text language: '.$language,
            'Eyebrow: '.($eyebrow !== '' ? '"'.$eyebrow.'"' : '[none]'),
            'Headline: '.($headline !== '' ? '"'.$headline.'"' : '[none]'),
            'Support line: '.($subheadline !== '' ? '"'.$subheadline.'"' : '[none]'),
            'CTA: '.($cta !== '' ? '"'.$cta.'"' : '[none]'),
            'Instagram handle: '.($handle !== '' ? '"'.$handle.'"' : '[none]'),
            'Poll question: '.($pollQuestion !== '' ? '"'.$pollQuestion.'"' : '[none]'),
            'Poll options: '.($pollOptions !== []
                ? json_encode(
                    $pollOptions,
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
                )
                : '[none]'),
        ];

        return implode("\n", [
            'Transform the supplied 9:16 Story reference into a fully finished, professionally designed Instagram Story advertisement/creative.',
            'Output: one vertical 1024x1824 image. The result must look like a finished designer-made Story, not a base image waiting for overlays.',
            ...$style,
            ...$copyRules,
            ...$copy,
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
                ? 'Visual Critic revision feedback from the previous attempt: '.
                    json_encode(
                        $revisionFeedback,
                        JSON_UNESCAPED_UNICODE
                        | JSON_UNESCAPED_SLASHES,
                    )
                : '',
            'Preserve realism. Do not fabricate extra products, people, logos, brand marks, watermarks, prices or operational claims.',
            'The final hierarchy should feel balanced: strong elegant headline, product as hero, concise CTA, subtle handle, generous breathing room.',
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
