<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialContentCalendarItem;
use App\Models\SocialSourceAsset;
use App\Models\SocialVisualAsset;
use App\Models\SocialVisualGenerationRun;
use App\Models\Tenant;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

final class GenerateTenantVisualAsset
{
    public function __construct(
        private readonly SelectTenantSourceImage $sourceSelector,
        private readonly BuildTenantTrendIntelligence $trendIntelligence,
        private readonly BuildTenantSeasonalityIntelligence $seasonality,
        private readonly GenerateVisualImage $imageGenerator,
        private readonly ChooseStoryCreativeDirection $creativeDirection,
    ) {}

    public function generate(
        Tenant $tenant,
        SocialContentCalendarItem $calendarItem,
        SocialVisualGenerationRun $generationRun,
        ?SocialVisualAsset $supersedes = null,
        array $revisionFeedback = [],
    ): SocialVisualAsset {
        $calendarItem->loadMissing('draft');

        $draft = $calendarItem->draft;
        if (! $draft || $draft->tenant_id !== $tenant->id) {
            throw new RuntimeException('Calendar item draft is unavailable for visual generation.');
        }

        if ($draft->status !== 'approved') {
            throw new RuntimeException('Only Critic-approved drafts can produce visual assets.');
        }

        $allowAiImages = $this->allowAiImages($generationRun);
        $allowAiStoryImages = $this->allowAiStoryImages($generationRun);
        $storyVisualMode = $this->storyVisualMode($generationRun);

        if (in_array($draft->content_type, ['photo', 'story'], true)) {
            $selection = null;

            if ($supersedes !== null
                && ($revisionFeedback['replace_source'] ?? false) !== true
                && is_array($supersedes->metadata)
                && is_numeric($supersedes->metadata['source_media_asset_id'] ?? null)) {
                $revisionSource = SocialSourceAsset::query()
                    ->where('tenant_id', $tenant->id)
                    ->whereKey((int) $supersedes->metadata['source_media_asset_id'])
                    ->where('status', 'active')
                    ->where('ai_enabled', true)
                    ->where('asset_type', 'image')
                    ->first();

                if ($revisionSource) {
                    $selection = [
                        'asset' => $revisionSource,
                        'confidence' => (string) (
                            $supersedes->metadata['selection_confidence']
                            ?? $supersedes->metadata['source_selection_confidence']
                            ?? 'medium'
                        ),
                        'rationale' => (string) (
                            $supersedes->metadata['selection_rationale']
                            ?? $supersedes->metadata['source_selection_rationale']
                            ?? 'Preserved the original real Media Library source during visual revision.'
                        ),
                    ];
                }
            }

            $selection ??= $this->sourceSelector->select(
                $tenant,
                $calendarItem,
                $revisionFeedback,
            );

            if (! is_array($selection)
                || ! ($selection['asset'] ?? null) instanceof SocialSourceAsset) {
                throw new RuntimeException(
                    'Inventory-grounded visual required: no suitable real Media Library image matched this '.
                    $draft->content_type.
                    ' draft. Visual Creator will not invent a product or subject that the business may not offer.',
                );
            }

            try {
                $shouldEnhanceStory = $draft->content_type === 'story'
                    && $allowAiImages
                    && $allowAiStoryImages
                    && $storyVisualMode === 'ai_enhance'
                    && ! $this->storySourceGoodEnough($selection['asset']);

                if ($shouldEnhanceStory) {
                    return $this->transformStoryFromSourceImage(
                        $tenant,
                        $calendarItem,
                        $generationRun,
                        $selection['asset'],
                        (string) ($selection['confidence'] ?? 'low'),
                        (string) ($selection['rationale'] ?? ''),
                        $supersedes,
                        $revisionFeedback,
                    );
                }

                return $this->fromSourceImage(
                    $tenant,
                    $calendarItem,
                    $generationRun,
                    $selection['asset'],
                    (string) ($selection['confidence'] ?? 'low'),
                    (string) ($selection['rationale'] ?? ''),
                    $supersedes,
                    $revisionFeedback,
                );
            } catch (Throwable $exception) {
                throw new RuntimeException(
                    'Inventory-grounded visual generation failed. The system will not fall back to an invented product image: '.
                    $exception->getMessage(),
                    previous: $exception,
                );
            }
        }

        $selection = $this->imageGenerator->selection($generationRun);
        $provider = $selection['provider'];
        $model = $selection['model'];
        $quality = (string) config('social.openai.visual.quality', 'medium');
        $size = in_array($draft->content_type, ['reel', 'story'], true)
            ? '1024x1824'
            : '1024x1280';
        $purpose = match ($draft->content_type) {
            'carousel' => 'carousel_cover',
            'story' => 'story_image',
            'reel' => 'reel_cover',
            default => 'post_image',
        };

        $source = is_array($draft->source_snapshot) ? $draft->source_snapshot : [];
        $businessFacts = is_array($source['business_facts'] ?? null)
            ? $source['business_facts']
            : [];

        $storyStylePreset = null;
        $creativeDirection = [];
        if ($draft->content_type === 'story') {
            $storyStylePreset = $this->storyStylePreset(
                $businessFacts,
                [],
            );
            $storySeasonality = $this->seasonality->build(
                $tenant,
                365,
                3,
            );
            $settings = $tenant->settings()->first();
            $trendEnabled = $settings?->agentEnabled(
                'trend_intelligence',
                true,
            ) ?? true;
            $storyTrend = $trendEnabled
                ? $this->trendIntelligence->build($tenant)
                : [
                    'active_count' => 0,
                    'reliable_trends' => [],
                    'provisional_trends' => [],
                ];

            $creativeDirection = $this->creativeDirection->choose(
                $tenant,
                $draft,
                $businessFacts,
                [],
                $storyTrend,
                $storySeasonality,
                $supersedes,
            );
        }

        $prompt = $this->prompt(
            $draft->content_type,
            $draft->visual_brief,
            $draft->angle,
            $draft->target_audience,
            $businessFacts,
            $revisionFeedback,
            $storyStylePreset,
            $creativeDirection,
        );

        $generated = $this->imageGenerator->generate(
            $provider,
            $model,
            $prompt,
            $size,
            $quality,
            (int) $tenant->id,
        );

        $bytes = $generated['bytes'];

        $imageInfo = @getimagesizefromstring($bytes);
        if (! is_array($imageInfo) || ($imageInfo[0] ?? 0) < 1 || ($imageInfo[1] ?? 0) < 1) {
            throw new RuntimeException('Visual Creator returned an unreadable image.');
        }

        $groupUuid = $supersedes?->asset_group_uuid ?? (string) Str::uuid();
        $version = $supersedes
            ? (int) SocialVisualAsset::query()
                ->where('tenant_id', $tenant->id)
                ->where('asset_group_uuid', $groupUuid)
                ->max('version') + 1
            : 1;

        $path = sprintf(
            'tenants/%d/visuals/%s/v%d.jpg',
            $tenant->id,
            $groupUuid,
            $version,
        );

        $disk = Storage::disk('local');
        if (! $disk->put($path, $bytes)) {
            throw new RuntimeException('Unable to persist generated visual asset.');
        }

        try {
            return SocialVisualAsset::query()->create([
                'tenant_id' => $tenant->id,
                'visual_generation_run_id' => $generationRun->id,
                'calendar_item_id' => $calendarItem->id,
                'social_content_draft_id' => $draft->id,
                'asset_group_uuid' => $groupUuid,
                'supersedes_asset_id' => $supersedes?->id,
                'version' => $version,
                'status' => 'generated',
                'asset_type' => 'image',
                'purpose' => $purpose,
                'disk' => 'local',
                'path' => $path,
                'mime_type' => 'image/jpeg',
                'width' => (int) $imageInfo[0],
                'height' => (int) $imageInfo[1],
                'bytes' => strlen($bytes),
                'model' => mb_substr((string) $generated['model'], 0, 100),
                'prompt_hash' => hash('sha256', $prompt),
                'metadata' => [
                    'quality' => $quality,
                    'requested_size' => $size,
                    'image_generation_provider' => $generated['provider'],
                    'image_generation_model' => $generated['model'],
                    'image_generation_metadata' =>
                        $generated['provider_metadata'] ?? [],
                    'origin' => 'ai_generated',
                    'ai_generated' => true,
                    'ai_modified' => true,
                    'critic_required' => true,
                    'content_type' => $draft->content_type,
                    'purpose' => $purpose,
                    'revision' => $supersedes !== null,
                    'revision_feedback' => $revisionFeedback,
                    'revised_prompt' => $generated['revised_prompt'] ?? null,
                    'visual_brief' => $draft->visual_brief,
                    'story_style_preset' => $storyStylePreset,
                    'creative_direction' => $creativeDirection,
                    'shadow_mode' => true,
                    'text_policy' => 'textless_base_image',
                    'publishing_allowed' => false,
                ],
                'generated_at' => now(),
            ]);
        } catch (\Throwable $exception) {
            $disk->delete($path);
            throw $exception;
        }
    }

    private function transformStoryFromSourceImage(
        Tenant $tenant,
        SocialContentCalendarItem $calendarItem,
        SocialVisualGenerationRun $generationRun,
        SocialSourceAsset $source,
        string $selectionConfidence,
        string $selectionRationale,
        ?SocialVisualAsset $supersedes = null,
        array $revisionFeedback = [],
    ): SocialVisualAsset {
        $draft = $calendarItem->draft;
        if (! $draft || $draft->content_type !== 'story') {
            throw new RuntimeException('Story source transformation requires an approved image Story draft.');
        }

        $stream = Storage::disk($source->disk)->readStream($source->path);
        if (! is_resource($stream)) {
            throw new RuntimeException('Unable to read selected Story source image.');
        }

        try {
            $sourceBytes = stream_get_contents($stream);
        } finally {
            fclose($stream);
        }

        if (! is_string($sourceBytes) || strlen($sourceBytes) < 1024) {
            throw new RuntimeException('Selected Story source image is empty or unreadable.');
        }

        $sourceSnapshot = is_array($draft->source_snapshot) ? $draft->source_snapshot : [];
        $businessFacts = is_array($sourceSnapshot['business_facts'] ?? null)
            ? $sourceSnapshot['business_facts']
            : [];
        $sourceMetadata = is_array($source->metadata) ? $source->metadata : [];
        $imageProfile = is_array($sourceMetadata['image_profile'] ?? null)
            ? $sourceMetadata['image_profile']
            : [];

        $storyStylePreset = $this->storyStylePreset(
            $businessFacts,
            $imageProfile,
        );

        $settings = $tenant->settings()->first();
        $trendEnabled = $settings?->agentEnabled('trend_intelligence', true) ?? true;
        $trend = $trendEnabled
            ? $this->trendIntelligence->build($tenant)
            : ['active_count' => 0, 'reliable_trends' => [], 'provisional_trends' => []];
        $seasonality = $this->seasonality->build($tenant, 365, 3);

        $creativeDirection = $this->creativeDirection->choose(
            $tenant,
            $draft,
            $businessFacts,
            $imageProfile,
            $trend,
            $seasonality,
            $supersedes,
        );

        $prompt = $this->storySourceTransformPrompt(
            $draft->visual_brief,
            $draft->angle,
            $draft->target_audience,
            $businessFacts,
            $imageProfile,
            $trend,
            $seasonality,
            $revisionFeedback,
            $storyStylePreset,
            $creativeDirection,
        );

        $selection = $this->imageGenerator->selection($generationRun);
        $provider = $selection['provider'];
        $model = $selection['model'];
        $quality = (string) config('social.openai.visual.quality', 'medium');
        $filename = 'source.'.match ($source->mime_type) {
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => 'jpg',
        };

        $generated = $this->imageGenerator->generate(
            $provider,
            $model,
            $prompt,
            '1024x1824',
            $quality,
            (int) $tenant->id,
            [[
                'bytes' => $sourceBytes,
                'mime_type' => $source->mime_type,
                'filename' => $filename,
            ]],
        );

        $bytes = $generated['bytes'];

        $imageInfo = @getimagesizefromstring($bytes);
        if (! is_array($imageInfo)
            || ($imageInfo[0] ?? 0) < 1
            || ($imageInfo[1] ?? 0) < 1) {
            throw new RuntimeException('Transformed Story image is unreadable.');
        }

        $groupUuid = $supersedes?->asset_group_uuid ?? (string) Str::uuid();
        $version = $supersedes
            ? (int) SocialVisualAsset::query()
                ->where('tenant_id', $tenant->id)
                ->where('asset_group_uuid', $groupUuid)
                ->max('version') + 1
            : 1;
        $path = sprintf(
            'tenants/%d/visuals/%s/v%d.jpg',
            $tenant->id,
            $groupUuid,
            $version,
        );

        $disk = Storage::disk('local');
        if (! $disk->put($path, $bytes)) {
            throw new RuntimeException('Unable to persist transformed Story image.');
        }

        try {
            $visual = SocialVisualAsset::query()->create([
                'tenant_id' => $tenant->id,
                'visual_generation_run_id' => $generationRun->id,
                'calendar_item_id' => $calendarItem->id,
                'social_content_draft_id' => $draft->id,
                'asset_group_uuid' => $groupUuid,
                'supersedes_asset_id' => $supersedes?->id,
                'version' => $version,
                'status' => 'generated',
                'asset_type' => 'image',
                'purpose' => 'story_image',
                'disk' => 'local',
                'path' => $path,
                'mime_type' => 'image/jpeg',
                'width' => (int) $imageInfo[0],
                'height' => (int) $imageInfo[1],
                'bytes' => strlen($bytes),
                'model' => mb_substr((string) $generated['model'], 0, 100),
                'prompt_hash' => hash('sha256', $prompt),
                'metadata' => [
                    'content_type' => 'story',
                    'purpose' => 'story_image',
                    'origin' => 'source_media_transformed',
                    'ai_generated' => false,
                    'ai_modified' => true,
                    'critic_required' => true,
                    'story_visual_mode' => 'ai_enhance',
                    'real_source_media' => true,
                    'inventory_grounding_required' => true,
                    'inventory_grounding_mode' => 'reference_locked_transform',
                    'source_identity_lock' => true,
                    'source_media_asset_id' => $source->id,
                    'source_media_uuid' => $source->uuid,
                    'source_transform' => true,
                    'source_transform_strategy' =>
                        $generated['provider'].'_image_reference_edit',
                    'image_generation_provider' => $generated['provider'],
                    'image_generation_model' => $generated['model'],
                    'image_generation_metadata' =>
                        $generated['provider_metadata'] ?? [],
                    'story_style_preset' => $storyStylePreset,
                    'creative_direction' => $creativeDirection,
                    'revision' => $supersedes !== null,
                    'revision_feedback' => $revisionFeedback,
                    'selection_confidence' => $selectionConfidence,
                    'selection_rationale' => mb_substr($selectionRationale, 0, 1200),
                    'visual_brief' => $draft->visual_brief,
                    'quality' => $quality,
                    'requested_size' => '1024x1824',
                    'revised_prompt' =>
                        $generated['revised_prompt'] ?? null,
                    'trend_context' => [
                        'reliable_count' => count($trend['reliable_trends'] ?? []),
                        'topics' => collect($trend['reliable_trends'] ?? [])
                            ->pluck('topic')
                            ->filter()
                            ->take(5)
                            ->values()
                            ->all(),
                    ],
                    'seasonality_context' => [
                        'current_month' => $seasonality['calendar']['current_month_name'] ?? null,
                        'current_quarter' => $seasonality['calendar']['current_quarter'] ?? null,
                    ],
                    'text_policy' => 'textless_base_image',
                    'shadow_mode' => true,
                    'publishing_allowed' => false,
                ],
                'generated_at' => now(),
            ]);

            SocialSourceAsset::query()
                ->whereKey($source->id)
                ->increment('usage_count');
            $source->forceFill(['last_used_at' => now()])->save();

            return $visual;
        } catch (Throwable $exception) {
            $disk->delete($path);
            throw $exception;
        }
    }

    /** @param array<string,mixed> $businessFacts
     *  @param array<string,mixed> $imageProfile
     *  @param array<string,mixed> $trend
     *  @param array<string,mixed> $seasonality
     */
    private function storySourceTransformPrompt(
        ?string $visualBrief,
        ?string $angle,
        ?string $targetAudience,
        array $businessFacts,
        array $imageProfile,
        array $trend,
        array $seasonality,
        array $revisionFeedback,
        string $storyStylePreset,
        array $creativeDirection,
    ): string {
        $reliableTrends = collect($trend['reliable_trends'] ?? [])
            ->take(5)
            ->map(static fn (array $row): array => [
                'topic' => $row['topic'] ?? null,
                'summary' => $row['summary'] ?? null,
                'angle_hint' => $row['angle_hint'] ?? null,
                'confidence' => $row['confidence'] ?? null,
            ])
            ->values()
            ->all();

        $calendar = is_array($seasonality['calendar'] ?? null)
            ? $seasonality['calendar']
            : [];

        $signatureInstructions = $storyStylePreset === 'floral_brand_system'
            ? [
                'Brand system: PREMIUM FLORAL. Preserve a refined florist identity, realistic flowers and premium product presentation, but DO NOT force one fixed blush/cream composition.',
                'This Story must follow the supplied per-Story creative direction. Brand consistency comes from quality, restraint and product realism, not from repeating the same palette, lighting or layout.',
            ]
            : [
                'Brand system: PREMIUM EDITORIAL. Preserve premium realism and brand fit while allowing meaningful variation in palette, lighting and composition.',
            ];

        $directionInstructions = [
            'PER-STORY CREATIVE DIRECTION:',
            'Style family: '.(string) ($creativeDirection['style_family'] ?? 'editorial'),
            'Composition family: '.(string) ($creativeDirection['composition_family'] ?? 'balanced'),
            'Palette family: '.(string) ($creativeDirection['palette_family'] ?? 'source_driven'),
            'Lighting family: '.(string) ($creativeDirection['lighting_family'] ?? 'natural'),
            'Layout family: '.(string) ($creativeDirection['layout_family'] ?? 'editorial'),
            'Art direction: '.(string) ($creativeDirection['art_direction'] ?? ''),
            'Treat this direction as materially different from recent Story visuals while preserving the real product identity and business brand.',
            'Do not drift back to the old repeated centered blush/cream floral template unless this exact direction explicitly requests it.',
        ];

        return implode("\n", [
            'Transform the supplied real business photo into a new, premium Instagram Story creative.',
            ...$signatureInstructions,
            ...$directionInstructions,
            'INVENTORY GROUNDING IS THE #1 RULE. The supplied image is the factual visual reference and must remain recognizably the same real product/arrangement.',
            'Preserve the exact visible product identity, flower/product types, dominant colors, wrapping/packaging, proportions and important distinctive details.',
            'Do NOT add, substitute, upgrade or invent flower varieties, bouquet ingredients, products, packaging styles or sellable items that are not visibly supported by the source image.',
            'You may change only presentation-level elements such as crop, framing, background treatment, lighting and non-product decorative atmosphere. If uncertain whether an element is part of the sellable product, preserve it rather than redesigning it.',
            'Do not merely resize, center-crop, blur-background, or repost the input. Create a meaningfully redesigned social-media composition around the real source subject without changing what the business appears to sell.',
            'Output requirement: vertical 9:16 Story creative, 1024x1824. Keep the primary subject clear and away from extreme top/bottom Instagram UI zones.',
            'Creative objective: high-engagement, contemporary Instagram Story aesthetics with strong visual hierarchy, depth, tasteful editorial lighting, modern composition, and scroll-stopping framing. There is no guarantee of virality; optimize the creative treatment for attention and brand fit.',
            'Use trend context only as visual inspiration when reliable trends are supplied. Never render trend claims or invent facts because a topic is trending.',
            'Use calendar/season context only for mood, palette, atmosphere, props, or composition when appropriate. Do not invent seasonal availability, discounts, weather, holidays, events, or urgency.',
            'Business facts: '.json_encode(
                $businessFacts,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            ),
            'AI analysis of the real source image: '.json_encode(
                $imageProfile,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            ),
            'Reliable tenant trend inspiration: '.json_encode(
                $reliableTrends,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            ),
            'Current calendar context: '.json_encode([
                'month' => $calendar['current_month_name'] ?? null,
                'quarter' => $calendar['current_quarter'] ?? null,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'Creative angle: '.mb_substr(trim((string) $angle), 0, 800),
            'Target audience: '.mb_substr(trim((string) $targetAudience), 0, 500),
            'Story visual brief: '.mb_substr(trim((string) $visualBrief), 0, 1400),
            $revisionFeedback !== []
                ? 'Visual Critic revision feedback: '.json_encode(
                    $revisionFeedback,
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
                )
                : '',
            'Keep the base image text-free. Do not render captions, logos, watermarks, prices, fake UI, stickers, polls, links, gibberish, pseudo-letters or fabricated brand marks.',
            'Leave intentional safe negative space where a later verified overlay could be added, but the generated image itself must contain no text.',
            'Do not fabricate extra products, flowers, bouquet ingredients, packaging, awards, testimonials, celebrities, locations, promotions or operational claims.',
            'The result should clearly look like a designed Story creative derived from the source photo, not the unchanged uploaded photo.',
        ]);
    }

    /** @param array<string,mixed> $businessFacts
     *  @param array<string,mixed> $imageProfile
     */
    private function storyStylePreset(
        array $businessFacts,
        array $imageProfile,
    ): string {
        $haystack = mb_strtolower(json_encode(
            [
                'business_facts' => $businessFacts,
                'image_profile' => $imageProfile,
            ],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        ) ?: '');

        foreach ([
            'flower',
            'flowers',
            'floral',
            'florist',
            'bouquet',
            'rose',
            'цветок',
            'цветы',
            'цветоч',
            'букет',
            'ծաղիկ',
            'ծաղկ',
            'փունջ',
        ] as $needle) {
            if (str_contains($haystack, $needle)) {
                return 'floral_brand_system';
            }
        }

        return 'editorial_brand_system';
    }

    private function fromSourceImage(
        Tenant $tenant,
        SocialContentCalendarItem $calendarItem,
        SocialVisualGenerationRun $generationRun,
        SocialSourceAsset $source,
        string $selectionConfidence,
        string $selectionRationale,
        ?SocialVisualAsset $supersedes = null,
        array $revisionFeedback = [],
    ): SocialVisualAsset {
        $draft = $calendarItem->draft;
        if (! $draft) {
            throw new RuntimeException('Calendar item draft is unavailable for source-image selection.');
        }

        $sourcePath = tempnam(sys_get_temp_dir(), 'smm-source-image-');
        $outputPath = tempnam(sys_get_temp_dir(), 'smm-source-image-out-');

        if ($sourcePath === false || $outputPath === false) {
            throw new RuntimeException('Unable to create temporary source-image files.');
        }

        @unlink($outputPath);
        $outputPath .= '.jpg';

        try {
            $stream = Storage::disk($source->disk)->readStream($source->path);
            if (! is_resource($stream)) {
                throw new RuntimeException('Unable to read selected source image.');
            }

            $target = fopen($sourcePath, 'wb');
            if (! is_resource($target)) {
                fclose($stream);
                throw new RuntimeException('Unable to create local source-image file.');
            }

            try {
                stream_copy_to_stream($stream, $target);
            } finally {
                fclose($stream);
                fclose($target);
            }

            [$outputWidth, $outputHeight] = $draft->content_type === 'story'
                ? [1080, 1920]
                : match ($source->orientation) {
                    'vertical' => [1080, 1350],
                    'horizontal' => [1080, 566],
                    default => [1080, 1080],
                };

            $filter = sprintf(
                'scale=%d:%d:force_original_aspect_ratio=increase,crop=%d:%d',
                $outputWidth,
                $outputHeight,
                $outputWidth,
                $outputHeight,
            );

            $process = new Process([
                'ffmpeg',
                '-hide_banner',
                '-loglevel', 'error',
                '-i', $sourcePath,
                '-frames:v', '1',
                '-vf', $filter,
                '-q:v', '2',
                '-y',
                $outputPath,
            ]);
            $process->setTimeout(60);
            $process->run();

            if (! $process->isSuccessful()
                || ! is_file($outputPath)
                || filesize($outputPath) < 1024) {
                throw new RuntimeException('FFmpeg could not prepare the selected source image.');
            }

            $bytes = file_get_contents($outputPath);
            if (! is_string($bytes) || $bytes === '') {
                throw new RuntimeException('Prepared source image is empty.');
            }

            $imageInfo = @getimagesizefromstring($bytes);
            if (! is_array($imageInfo)
                || ($imageInfo[0] ?? 0) < 1
                || ($imageInfo[1] ?? 0) < 1) {
                throw new RuntimeException('Prepared source image is unreadable.');
            }

            $storyContext = [];
            if ($draft->content_type === 'story') {
                $sourceSnapshot = is_array($draft->source_snapshot)
                    ? $draft->source_snapshot
                    : [];
                $businessFacts = is_array(
                    $sourceSnapshot['business_facts'] ?? null
                )
                    ? $sourceSnapshot['business_facts']
                    : [];
                $sourceMetadata = is_array($source->metadata)
                    ? $source->metadata
                    : [];
                $imageProfile = is_array(
                    $sourceMetadata['image_profile'] ?? null
                )
                    ? $sourceMetadata['image_profile']
                    : [];
                $storyStylePreset = $this->storyStylePreset(
                    $businessFacts,
                    $imageProfile,
                );
                $settings = $tenant->settings()->first();
                $trendEnabled =
                    $settings?->agentEnabled('trend_intelligence', true)
                    ?? true;
                $trend = $trendEnabled
                    ? $this->trendIntelligence->build($tenant)
                    : [
                        'active_count' => 0,
                        'reliable_trends' => [],
                        'provisional_trends' => [],
                    ];
                $seasonality = $this->seasonality->build(
                    $tenant,
                    365,
                    3,
                );
                $creativeDirection = $this->creativeDirection->choose(
                    $tenant,
                    $draft,
                    $businessFacts,
                    $imageProfile,
                    $trend,
                    $seasonality,
                    $supersedes,
                );

                $storyContext = [
                    'story_style_preset' => $storyStylePreset,
                    'creative_direction' => $creativeDirection,
                    'story_visual_mode' =>
                        $this->storyVisualMode($generationRun),
                    'trend_context' => [
                        'reliable_count' => count(
                            $trend['reliable_trends'] ?? []
                        ),
                        'topics' => collect(
                            $trend['reliable_trends'] ?? []
                        )
                            ->pluck('topic')
                            ->filter()
                            ->take(5)
                            ->values()
                            ->all(),
                    ],
                    'seasonality_context' => [
                        'current_month' =>
                            $seasonality['calendar']['current_month_name']
                            ?? null,
                        'current_quarter' =>
                            $seasonality['calendar']['current_quarter']
                            ?? null,
                    ],
                ];
            }

            $groupUuid = $supersedes?->asset_group_uuid ?? (string) Str::uuid();
            $version = $supersedes
                ? (int) SocialVisualAsset::query()
                    ->where('tenant_id', $tenant->id)
                    ->where('asset_group_uuid', $groupUuid)
                    ->max('version') + 1
                : 1;
            $path = sprintf(
                'tenants/%d/visuals/%s/v%d.jpg',
                $tenant->id,
                $groupUuid,
                $version,
            );

            $disk = Storage::disk('local');
            if (! $disk->put($path, $bytes)) {
                throw new RuntimeException('Unable to persist selected source image.');
            }

            try {
                $visual = SocialVisualAsset::query()->create([
                    'tenant_id' => $tenant->id,
                    'visual_generation_run_id' => $generationRun->id,
                    'calendar_item_id' => $calendarItem->id,
                    'social_content_draft_id' => $draft->id,
                    'asset_group_uuid' => $groupUuid,
                    'supersedes_asset_id' => $supersedes?->id,
                    'version' => $version,
                    'status' => 'generated',
                    'asset_type' => 'image',
                    'purpose' => $draft->content_type === 'story'
                        ? 'story_image'
                        : 'post_image',
                    'disk' => 'local',
                    'path' => $path,
                    'mime_type' => 'image/jpeg',
                    'width' => (int) $imageInfo[0],
                    'height' => (int) $imageInfo[1],
                    'bytes' => strlen($bytes),
                    'model' => 'tenant-source-media',
                    'prompt_hash' => hash(
                        'sha256',
                        $source->uuid.'|'.$draft->id.'|'.$selectionRationale,
                    ),
                    'metadata' => [
                        'content_type' => $draft->content_type,
                        'purpose' => $draft->content_type === 'story'
                            ? 'story_image'
                            : 'post_image',
                        'origin' => 'source_media_direct',
                        'ai_generated' => false,
                        'ai_modified' => false,
                        'critic_required' => false,
                        ...$storyContext,
                        'real_source_media' => true,
                        'inventory_grounding_required' => true,
                        'inventory_grounding_mode' => 'exact_real_source',
                        'source_identity_lock' => true,
                        'source_media_asset_id' => $source->id,
                        'source_media_uuid' => $source->uuid,
                        'selection_confidence' => $selectionConfidence,
                        'selection_rationale' => mb_substr($selectionRationale, 0, 1200),
                        'revision' => $supersedes !== null,
                        'revision_feedback' => $revisionFeedback,
                        'visual_brief' => $draft->visual_brief,
                        'normalization' => [
                            'strategy' => 'center_crop_instagram_safe_ratio',
                            'output_width' => (int) $imageInfo[0],
                            'output_height' => (int) $imageInfo[1],
                        ],
                        'shadow_mode' => true,
                        'publishing_allowed' => false,
                    ],
                    'generated_at' => now(),
                ]);

                SocialSourceAsset::query()
                    ->whereKey($source->id)
                    ->increment('usage_count');

                $source->forceFill(['last_used_at' => now()])->save();

                return $visual;
            } catch (Throwable $exception) {
                $disk->delete($path);
                throw $exception;
            }
        } finally {
            @unlink($sourcePath);
            @unlink($outputPath);
        }
    }

    private function allowAiImages(
        SocialVisualGenerationRun $generationRun,
    ): bool {
        $request = is_array($generationRun->request)
            ? $generationRun->request
            : [];

        return (bool) ($request['allow_ai_images'] ?? true);
    }

    private function allowAiStoryImages(
        SocialVisualGenerationRun $generationRun,
    ): bool {
        $request = is_array($generationRun->request)
            ? $generationRun->request
            : [];

        if (array_key_exists('allow_ai_story_images', $request)) {
            return (bool) $request['allow_ai_story_images'];
        }

        return ($request['story_rendering_mode'] ?? null)
            === 'ai_full_creative'
            && $this->allowAiImages($generationRun);
    }

    private function storyVisualMode(
        SocialVisualGenerationRun $generationRun,
    ): string {
        $request = is_array($generationRun->request)
            ? $generationRun->request
            : [];
        $mode = $request['story_visual_mode'] ?? null;

        if (in_array(
            $mode,
            ['smart_real_media', 'ai_enhance', 'ai_full_creative'],
            true,
        )) {
            return (string) $mode;
        }

        return ($request['story_rendering_mode'] ?? null)
            === 'ai_full_creative'
                ? 'ai_full_creative'
                : 'smart_real_media';
    }

    private function storySourceGoodEnough(
        SocialSourceAsset $source,
    ): bool {
        $metadata = is_array($source->metadata)
            ? $source->metadata
            : [];
        $profile = is_array($metadata['image_profile'] ?? null)
            ? $metadata['image_profile']
            : [];
        $confidence = (string) ($profile['confidence'] ?? 'medium');

        return (int) ($source->width ?? 0) >= 900
            && (int) ($source->height ?? 0) >= 1200
            && in_array(
                (string) ($source->orientation ?? ''),
                ['vertical', 'square'],
                true,
            )
            && $confidence !== 'low';
    }

    /** @param array<string,mixed> $businessFacts */
    private function prompt(
        string $contentType,
        ?string $visualBrief,
        ?string $angle,
        ?string $targetAudience,
        array $businessFacts,
        array $revisionFeedback,
        ?string $storyStylePreset = null,
        array $creativeDirection = [],
    ): string {
        $businessName = trim((string) ($businessFacts['business_name'] ?? ''));
        $industry = trim((string) ($businessFacts['industry'] ?? ''));
        $description = trim((string) ($businessFacts['description'] ?? ''));
        $city = trim((string) ($businessFacts['city'] ?? ''));

        $facts = array_filter([
            $businessName !== '' ? 'Business: '.$businessName : null,
            $industry !== '' ? 'Industry: '.$industry : null,
            $description !== '' ? 'Business description: '.mb_substr($description, 0, 1000) : null,
            $city !== '' ? 'City: '.$city : null,
        ]);

        $feedback = '';
        if ($revisionFeedback !== []) {
            $feedback = "\nRevision feedback from visual QC: ".
                json_encode(
                    $revisionFeedback,
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
                );
        }

        $storyDirection = $contentType === 'story'
            ? [
                'Story brand system: '.(string) ($storyStylePreset ?? 'editorial_brand_system').'.',
                'Use this per-Story creative direction instead of repeating a fixed template:',
                'Style family: '.(string) ($creativeDirection['style_family'] ?? 'editorial').'.',
                'Composition family: '.(string) ($creativeDirection['composition_family'] ?? 'balanced').'.',
                'Palette family: '.(string) ($creativeDirection['palette_family'] ?? 'source_driven').'.',                'Lighting family: '.(string) ($creativeDirection['lighting_family'] ?? 'natural').'.',
                'Layout family: '.(string) ($creativeDirection['layout_family'] ?? 'editorial').'.',
                'Art direction: '.(string) ($creativeDirection['art_direction'] ?? '').'.',
                'Make this Story visually distinct from recent Stories while keeping the business identity coherent.',
            ]
            : [];

        return implode("\n", [
            'Create a polished organic Instagram marketing visual for a real business.',
            ...$storyDirection,
            'This is a draft creative asset, not proof that any depicted product, place, person, event, or scene exists.',
            'Use only the factual business context below as authority. The visual brief and angle are creative direction, not factual evidence.',
            ...$facts,
            'Requested Instagram content type: '.$contentType,
            $contentType === 'story'
                ? 'Story composition requirement: vertical 9:16, keep the important subject and later-overlay safe area away from the top and bottom Instagram UI zones.'
                : '',
            'Creative angle: '.mb_substr(trim((string) $angle), 0, 800),
            'Target audience: '.mb_substr(trim((string) $targetAudience), 0, 500),
            'Visual brief: '.mb_substr(trim((string) $visualBrief), 0, 1400),
            'Style: premium, realistic, editorial social-media photography; natural light; believable materials and proportions; modern composition.',
            'Do not render any visible words, captions, logos, watermarks, QR codes, UI, price tags, signs created for the image, or brand marks.',
            'If the visual brief describes a headline, checklist, labels, questions, branded card, or other typography, translate that request into a polished TEXT-FREE base composition using layout, empty safe areas, icons, panels, dividers, or other non-text visual structure.',
            'Do not imitate copy with fake words, gibberish, placeholder text bars, pseudo-letters, or fabricated branding.',
            'Do not fabricate recognizable landmarks, products, uniforms, awards, testimonials, celebrities, or official affiliations.',
            'If the brief is too specific for the supported facts, make the scene more generic rather than inventing facts.',
            'Leave comfortable visual breathing room for a later verified text-overlay stage, but generate the base image itself without text.',
            $feedback,
        ]);
    }

    private function apiKey(): string
    {
        $key = config('social.openai.api_key');
        if (! is_string($key) || trim($key) === '') {
            throw new RuntimeException('OpenAI API key is not configured for Visual Creator.');
        }

        return $key;
    }

    private function failure(string $prefix, Response $response): string
    {
        $details = array_values(array_filter([
            $response->json('error.code'),
            $response->json('error.type'),
            is_string($response->json('error.message'))
                ? mb_substr((string) $response->json('error.message'), 0, 500)
                : null,
        ], static fn ($value): bool => is_string($value) && $value !== ''));

        return $prefix.' (HTTP '.$response->status()
            .($details !== [] ? ' / '.implode(' / ', $details) : '')
            .').';
    }
}
