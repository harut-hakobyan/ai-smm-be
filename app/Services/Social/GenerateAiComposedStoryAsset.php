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
        private readonly BuildAiStoryDesignPlan $designPlanner,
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
                'model' => mb_substr($model, 0, 100),
                'prompt_hash' => hash('sha256', $prompt),
                'metadata' => [
                    ...$metadata,
                    'origin' => 'ai_full_creative_background',
                    'story_rendering_mode' => 'ai_full_creative',
                    'final_render_provider' =>
                        'openai_background_plus_design_json_plus_gd_pending',
                    'ai_full_creative' => true,
                    'ai_design_background' => true,
                    'ai_design_skeleton' => false,
                    'ai_full_creative_quality' => $quality,
                    'ai_full_creative_base_asset_id' => $baseAsset->id,
                    'overlay_mode' => $overlayMode,
                    'overlay_rendered' => false,
                    'overlay_plan' => $plan,
                    'story_style_preset' => $stylePreset,
                    'text_policy' => 'ai_background_only',
                    'publishing_allowed' => false,
                    'shadow_mode' => true,
                    'revised_prompt' =>
                        $response->json('data.0.revised_prompt'),
                ],
                'generated_at' => now(),
            ]);

            $designPlan = $this->designPlanner->build(
                $tenant,
                $asset,
                $plan,
            );

            $asset->forceFill([
                'metadata' => [
                    ...(is_array($asset->metadata)
                        ? $asset->metadata
                        : []),
                    'ai_story_design_plan' => $designPlan,
                ],
            ])->save();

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
                'Art direction: premium luxury florist editorial photography for Instagram Story.',
                'Keep the real bouquet/product as the hero. Preserve the recognizable arrangement, flower types, dominant colors, wrapping and product identity from the supplied reference image.',
                'Use warm natural window light, blush/cream/beige tones, soft editorial shadows, refined depth and premium florist campaign styling.',
                'Compose the bouquet mainly in the middle/lower portion when natural, leaving genuine calm low-detail negative space in the upper safe area for later headline typography.',
                'Also leave a clean lower safe area that can accept a deterministic CTA and handle without covering the bouquet.',
                'Generate photography/composition only. Do not add graphic design UI.',
            ]
            : [
                'Art direction: premium editorial photography for Instagram Story.',
                'Keep the real subject/product as the hero and preserve its identity from the supplied reference image.',
                'Use refined negative space, restrained natural styling and a polished premium campaign photograph.',
                'Leave genuine upper and lower safe negative-space zones for later deterministic graphic design.',
                'Generate photography/composition only. Do not add graphic design UI.',
            ];

        $copyRules = [
            'CRITICAL: generate the BACKGROUND PHOTOGRAPH ONLY.',
            'DO NOT render letters, words, numbers, usernames, logos, pseudo-text, fake glyphs, captions, labels or readable signage anywhere in the image.',
            'DO NOT draw CTA pills, buttons, boxes, cards, borders, hearts, divider lines, arrows, icons, poll controls, frames, typography containers or other graphic-design UI.',
            'Do not invent public-facing claims, prices, discounts, urgency, links, awards or delivery promises.',
            'Preserve clean natural negative space instead of drawing placeholders.',
            'Respect Instagram Story top and bottom UI safe zones.',
        ];

        $copy = [
            'Text script/language that will be added later: '.$language,
            'Headline character count: '.mb_strlen($headline),
            'Support-line character count: '.mb_strlen($subheadline),
            'CTA character count: '.mb_strlen($cta),
            'Handle character count: '.mb_strlen($handle),
            'Poll-question character count: '.mb_strlen($pollQuestion),
            'Poll option count: '.count($pollOptions),
            'Reserve enough NATURAL empty photographic space for these lengths. Do not draw placeholder boxes or UI.',
        ];

        return implode("\n", [
            'Transform the supplied 9:16 Story reference into a premium Story BACKGROUND PHOTOGRAPH for a deterministic design renderer.',
            'Output: one vertical 1024x1824 premium photograph. It should be complete in subject composition, lighting, styling and negative-space balance, but must contain no graphic-design UI or typography.',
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
                ? 'Visual Critic revision feedback from the previous attempt. Use it only to improve photographic composition, product presentation, lighting and negative space. Never reproduce UI or quoted text from this feedback: '.
                    json_encode(
                        $revisionFeedback,
                        JSON_UNESCAPED_UNICODE
                        | JSON_UNESCAPED_SLASHES,
                    )
                : '',
            'Preserve realism. Do not fabricate extra products, people, logos, brand marks, watermarks, prices or operational claims.',
            'The photograph should reserve generous upper and lower negative space while keeping the product as hero. A separate structured design planner will decide every graphic/text element afterward.',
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
