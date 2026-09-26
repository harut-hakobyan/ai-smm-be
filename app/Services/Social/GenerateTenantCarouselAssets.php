<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialContentCalendarItem;
use App\Models\SocialSourceAsset;
use App\Models\SocialVisualAsset;
use App\Models\SocialVisualGenerationRun;
use App\Models\Tenant;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class GenerateTenantCarouselAssets
{
    public function __construct(
        private readonly PlanTenantCarouselAsset $planner,
        private readonly SelectTenantCarouselSourceImages $sourceSelector,
        private readonly GenerateVisualImage $imageGenerator,
    ) {}

    /**
     * @param Collection<int,SocialVisualAsset>|null $supersedes
     * @return Collection<int,SocialVisualAsset>
     */
    public function generate(
        Tenant $tenant,
        SocialContentCalendarItem $calendarItem,
        SocialVisualGenerationRun $generationRun,
        ?Collection $supersedes = null,
        array $revisionFeedback = [],
    ): Collection {
        $calendarItem->loadMissing('draft');
        $draft = $calendarItem->draft;

        if (! $draft || $draft->tenant_id !== $tenant->id) {
            throw new RuntimeException(
                'Calendar item draft is unavailable for carousel generation.',
            );
        }

        if ($draft->status !== 'approved' || $draft->content_type !== 'carousel') {
            throw new RuntimeException(
                'Only Critic-approved carousel drafts can produce carousel assets.',
            );
        }

        $plan = $this->planner->plan(
            $tenant,
            $calendarItem,
            $revisionFeedback,
        );

        $explicitSourceSelection = $this->explicitSourceSelection(
            $tenant,
            $draft->visual_brief,
        );

        $sourceSelections = $explicitSourceSelection !== null
            ? collect($plan['slides'] ?? [])
                ->filter(static fn ($slide): bool => is_array($slide))
                ->mapWithKeys(static function (array $slide) use ($explicitSourceSelection): array {
                    $index = (int) ($slide['slide_index'] ?? 0);

                    return $index > 0
                        ? [$index => $explicitSourceSelection]
                        : [];
                })
                ->all()
            : $this->sourceSelector->select(
                $tenant,
                $calendarItem,
                $plan,
            );

        $previous = $supersedes ?? collect();

        $requiredSlideIndexes = collect($plan['slides'] ?? [])
            ->filter(static fn ($slide): bool => is_array($slide))
            ->map(static fn (array $slide): int => (int) ($slide['slide_index'] ?? 0))
            ->filter(static fn (int $index): bool => $index > 0)
            ->values();

        $missingGroundedSlides = $requiredSlideIndexes
            ->reject(function (int $index) use (
                $tenant,
                $previous,
                $sourceSelections,
                $explicitSourceSelection,
            ): bool {
                $superseded = $previous->first(
                    static fn (SocialVisualAsset $asset): bool =>
                        (int) (($asset->metadata['slide_index'] ?? 0)) === $index,
                );

                $selection = $explicitSourceSelection
                    ?? $this->preservedSourceSelection(
                        $tenant,
                        $superseded,
                    )
                    ?? ($sourceSelections[$index] ?? null);

                return is_array($selection)
                    && ($selection['asset'] ?? null) instanceof SocialSourceAsset;
            })
            ->values();

        if ($missingGroundedSlides->isNotEmpty()) {
            throw new RuntimeException(
                'Inventory-grounded carousel required: no suitable real Media Library source was found for slide(s) '.
                $missingGroundedSlides->implode(', ').
                '. Visual Creator will not invent products, flowers or sellable subjects that the business may not offer.',
            );
        }
        $carouselSetUuid = (string) (
            $previous
                ->map(static fn (SocialVisualAsset $asset): mixed =>
                    is_array($asset->metadata)
                        ? ($asset->metadata['carousel_set_uuid'] ?? null)
                        : null
                )
                ->filter()
                ->first()
            ?: Str::uuid()
        );

        $created = collect();

        try {
            foreach ($plan['slides'] as $slide) {
                $slideIndex = (int) $slide['slide_index'];

                /** @var SocialVisualAsset|null $superseded */
                $superseded = $previous
                    ->first(static fn (SocialVisualAsset $asset): bool =>
                        (int) (($asset->metadata['slide_index'] ?? 0)) === $slideIndex
                    );

                $sourceSelection = $explicitSourceSelection
                    ?? $this->preservedSourceSelection(
                        $tenant,
                        $superseded,
                    )
                    ?? ($sourceSelections[$slideIndex] ?? null);

                $created->push(
                    $this->generateSlide(
                        $tenant,
                        $calendarItem,
                        $generationRun,
                        $plan,
                        $slide,
                        $carouselSetUuid,
                        $superseded,
                        $revisionFeedback,
                        is_array($sourceSelection)
                            ? $sourceSelection
                            : null,
                    ),
                );
            }

            $assetIds = $created
                ->sortBy(static fn (SocialVisualAsset $asset): int =>
                    (int) ($asset->metadata['slide_index'] ?? 0)
                )
                ->pluck('id')
                ->map('intval')
                ->values()
                ->all();

            $sourceAssetIds = $created
                ->map(static fn (SocialVisualAsset $asset): mixed =>
                    is_array($asset->metadata)
                        ? ($asset->metadata['source_media_asset_id'] ?? null)
                        : null
                )
                ->filter(static fn ($value): bool => is_numeric($value))
                ->map('intval')
                ->unique()
                ->values()
                ->all();

            foreach ($created as $asset) {
                $metadata = is_array($asset->metadata)
                    ? $asset->metadata
                    : [];

                $asset->forceFill([
                    'metadata' => [
                        ...$metadata,
                        'carousel_asset_ids' => $assetIds,
                        'carousel_source_media_asset_ids' => $sourceAssetIds,
                    ],
                ])->save();
            }

            foreach ($sourceAssetIds as $sourceAssetId) {
                $sourceAsset = SocialSourceAsset::query()
                    ->where('tenant_id', $tenant->id)
                    ->whereKey($sourceAssetId)
                    ->first();

                if ($sourceAsset) {
                    $sourceAsset->increment('usage_count');
                    $sourceAsset->forceFill(['last_used_at' => now()])->save();
                }
            }

            return $created
                ->sortBy(static fn (SocialVisualAsset $asset): int =>
                    (int) ($asset->metadata['slide_index'] ?? 0)
                )
                ->values();
        } catch (Throwable $exception) {
            foreach ($created as $asset) {
                Storage::disk($asset->disk)->delete($asset->path);
                $asset->delete();
            }

            throw $exception;
        }
    }

    /**
     * @param array<string,mixed> $plan
     * @param array<string,mixed> $slide
     */
    private function generateSlide(
        Tenant $tenant,
        SocialContentCalendarItem $calendarItem,
        SocialVisualGenerationRun $generationRun,
        array $plan,
        array $slide,
        string $carouselSetUuid,
        ?SocialVisualAsset $supersedes,
        array $revisionFeedback,
        ?array $sourceSelection = null,
    ): SocialVisualAsset {
        $draft = $calendarItem->draft;

        $selection = $this->imageGenerator->selection($generationRun);
        $provider = $selection['provider'];
        $model = $selection['model'];
        $quality = (string) config('social.openai.visual.quality', 'medium');
        $size = '1024x1280';

        $source = is_array($draft->source_snapshot)
            ? $draft->source_snapshot
            : [];
        $businessFacts = is_array($source['business_facts'] ?? null)
            ? $source['business_facts']
            : [];

        if ($sourceSelection === null
            || ! ($sourceSelection['asset'] ?? null) instanceof SocialSourceAsset) {
            throw new RuntimeException(
                'Inventory-grounded carousel slide required: real Media Library source is missing.',
            );
        }

        $referenceImages = $this->referenceImages($sourceSelection);
        if ($referenceImages === []) {
            throw new RuntimeException(
                'Inventory-grounded carousel slide required: selected real Media Library source could not be read.',
            );
        }

        $prompt = $this->prompt(
            $draft->visual_brief,
            $draft->angle,
            $draft->target_audience,
            $businessFacts,
            $plan,
            $slide,
            $revisionFeedback,
            $sourceSelection,
        );

        $generated = $this->imageGenerator->generate(
            $provider,
            $model,
            $prompt,
            $size,
            $quality,
            (int) $tenant->id,
            $referenceImages,
        );

        $bytes = $generated['bytes'];

        $imageInfo = @getimagesizefromstring($bytes);

        if (! is_array($imageInfo)
            || ($imageInfo[0] ?? 0) < 1
            || ($imageInfo[1] ?? 0) < 1) {
            throw new RuntimeException(
                'Carousel Visual Creator returned an unreadable image.',
            );
        }

        $groupUuid = $supersedes?->asset_group_uuid ?? (string) Str::uuid();
        $version = $supersedes
            ? (int) SocialVisualAsset::query()
                ->where('tenant_id', $tenant->id)
                ->where('asset_group_uuid', $groupUuid)
                ->max('version') + 1
            : 1;

        $slideIndex = (int) $slide['slide_index'];
        $purpose = $slideIndex === 1
            ? 'carousel_cover'
            : 'carousel_slide';

        $path = sprintf(
            'tenants/%d/visuals/%s/v%d.jpg',
            $tenant->id,
            $groupUuid,
            $version,
        );

        $disk = Storage::disk('local');

        if (! $disk->put($path, $bytes)) {
            throw new RuntimeException(
                'Unable to persist generated carousel slide.',
            );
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
                    'content_type' => 'carousel',
                    'purpose' => $purpose,
                    'carousel_set_uuid' => $carouselSetUuid,
                    'slide_index' => $slideIndex,
                    'slide_count' => count($plan['slides']),
                    'slide_role' => $slide['role'],
                    'slide_plan' => $slide,
                    'carousel_theme' => $plan['theme'],
                    'carousel_continuity' => $plan['continuity'],
                    'carousel_rationale' => $plan['rationale'],
                    'carousel_evidence' => $plan['evidence'],
                    'quality' => $quality,
                    'requested_size' => $size,
                    'image_generation_provider' => $generated['provider'],
                    'image_generation_model' => $generated['model'],
                    'image_generation_metadata' =>
                        $generated['provider_metadata'] ?? [],
                    'revision' => $supersedes !== null,
                    'revision_feedback' => $revisionFeedback,
                    'revised_prompt' => $generated['revised_prompt'] ?? null,
                    'visual_brief' => $draft->visual_brief,
                    'source_media_based' => true,
                    'source_transform' => true,
                    'inventory_grounding_required' => true,
                    'inventory_grounding_mode' => 'reference_locked_transform',
                    'source_identity_lock' => true,
                    'source_media_asset_id' => $sourceSelection !== null
                        ? (int) $sourceSelection['asset']->id
                        : null,
                    'source_media_uuid' => $sourceSelection !== null
                        ? $sourceSelection['asset']->uuid
                        : null,
                    'source_selection_confidence' => $sourceSelection['confidence'] ?? null,
                    'source_selection_score' => $sourceSelection['score'] ?? null,
                    'source_selection_rationale' => $sourceSelection !== null
                        ? mb_substr(
                            (string) ($sourceSelection['rationale'] ?? ''),
                            0,
                            1200,
                        )
                        : null,
                    'source_reference_mode' => $sourceSelection !== null
                        ? 'ai_reference_transform'
                        : 'none',
                ],
                'generated_at' => now(),
            ]);
        } catch (Throwable $exception) {
            $disk->delete($path);

            throw $exception;
        }
    }


    /**
     * Honor an explicit Media Library asset requested by the approved brief.
     *
     * @return array{asset:SocialSourceAsset,confidence:string,rationale:string,score:float}|null
     */
    private function explicitSourceSelection(
        Tenant $tenant,
        ?string $visualBrief,
    ): ?array {
        if (! is_string($visualBrief) || trim($visualBrief) === '') {
            return null;
        }

        if (! preg_match(
            '/\\b(?:uploaded\\s+|media\\s+library\\s+)?asset\\s*#?\\s*(\\d+)\\b/i',
            $visualBrief,
            $matches,
        )) {
            return null;
        }

        $assetId = (int) ($matches[1] ?? 0);
        if ($assetId <= 0) {
            return null;
        }

        $asset = SocialSourceAsset::query()
            ->where('tenant_id', $tenant->id)
            ->whereKey($assetId)
            ->where('status', 'active')
            ->where('ai_enabled', true)
            ->where('asset_type', 'image')
            ->first();

        if (! $asset) {
            return null;
        }

        return [
            'asset' => $asset,
            'confidence' => 'high',
            'score' => 100.0,
            'rationale' => sprintf(
                'The approved carousel brief explicitly requires Media Library asset #%d, so every slide remains grounded to that exact tenant-owned source.',
                $asset->id,
            ),
        ];
    }

    /**
     * Keep the original real product reference during carousel revisions.
     *
     * @return array{asset:SocialSourceAsset,confidence:string,rationale:string,score:float}|null
     */
    private function preservedSourceSelection(
        Tenant $tenant,
        ?SocialVisualAsset $supersedes,
    ): ?array {
        if (! $supersedes || ! is_array($supersedes->metadata)) {
            return null;
        }

        $sourceId = $supersedes->metadata['source_media_asset_id'] ?? null;
        if (! is_numeric($sourceId)) {
            return null;
        }

        $asset = SocialSourceAsset::query()
            ->where('tenant_id', $tenant->id)
            ->whereKey((int) $sourceId)
            ->where('status', 'active')
            ->where('ai_enabled', true)
            ->where('asset_type', 'image')
            ->first();

        if (! $asset) {
            return null;
        }

        return [
            'asset' => $asset,
            'confidence' => (string) (
                $supersedes->metadata['source_selection_confidence']
                ?? 'medium'
            ),
            'score' => (float) (
                $supersedes->metadata['source_selection_score']
                ?? 0
            ),
            'rationale' => (string) (
                $supersedes->metadata['source_selection_rationale']
                ?? 'Preserved the original carousel Media Library source during revision.'
            ),
        ];
    }

    /**
     * @param array<string,mixed>|null $sourceSelection
     * @return array<int,array{bytes:string,mime_type:string,filename?:string}>
     */
    private function referenceImages(?array $sourceSelection): array
    {
        if ($sourceSelection === null
            || ! ($sourceSelection['asset'] ?? null) instanceof SocialSourceAsset) {
            return [];
        }

        /** @var SocialSourceAsset $asset */
        $asset = $sourceSelection['asset'];
        $mimeType = (string) ($asset->mime_type ?: 'image/jpeg');

        if (! in_array($mimeType, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            return [];
        }

        try {
            $bytes = Storage::disk($asset->disk)->get($asset->path);
        } catch (Throwable $exception) {
            report($exception);

            return [];
        }

        if (! is_string($bytes) || strlen($bytes) < 1024) {
            return [];
        }

        return [[
            'bytes' => $bytes,
            'mime_type' => $mimeType,
            'filename' => $asset->original_name ?: 'carousel-source-'.$asset->id.'.jpg',
        ]];
    }

    /**
     * @param array<string,mixed> $businessFacts
     * @param array<string,mixed> $plan
     * @param array<string,mixed> $slide
     */
    private function prompt(
        ?string $visualBrief,
        ?string $angle,
        ?string $targetAudience,
        array $businessFacts,
        array $plan,
        array $slide,
        array $revisionFeedback,
        ?array $sourceSelection = null,
    ): string {
        $businessName = trim(
            (string) ($businessFacts['business_name'] ?? ''),
        );
        $industry = trim((string) ($businessFacts['industry'] ?? ''));
        $description = trim(
            (string) ($businessFacts['description'] ?? ''),
        );
        $city = trim((string) ($businessFacts['city'] ?? ''));

        $facts = array_filter([
            $businessName !== '' ? 'Business: '.$businessName : null,
            $industry !== '' ? 'Industry: '.$industry : null,
            $description !== ''
                ? 'Business description: '.mb_substr($description, 0, 1000)
                : null,
            $city !== '' ? 'City: '.$city : null,
        ]);

        $feedback = $revisionFeedback !== []
            ? 'Revision feedback from carousel QC: '.json_encode(
                $revisionFeedback,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            )
            : null;

        $sourceReference = null;
        if ($sourceSelection !== null
            && ($sourceSelection['asset'] ?? null) instanceof SocialSourceAsset) {
            /** @var SocialSourceAsset $sourceAsset */
            $sourceAsset = $sourceSelection['asset'];
            $metadata = is_array($sourceAsset->metadata)
                ? $sourceAsset->metadata
                : [];
            $profile = is_array($metadata['image_profile'] ?? null)
                ? $metadata['image_profile']
                : [];

            $sourceReference = implode("\n", [
                'REAL MEDIA LIBRARY REFERENCE IS ATTACHED. INVENTORY GROUNDING IS THE #1 RULE.',
                'Use the attached client-owned image as the factual visual base for this slide.',
                'Preserve the exact recognizable product/subject identity, visible flower or product types, dominant colors, wrapping/packaging, proportions and important distinctive details.',
                'Do NOT add, substitute, upgrade or invent flower varieties, bouquet ingredients, products, packaging styles or other sellable items that are not visibly supported by the source image.',
                'You may improve framing, background, lighting, styling and composition, but only with non-product presentation changes. Do not replace the product with a different random product, bouquet, flower mix or unrelated subject.',
                'The result should be a newly designed carousel slide based on this real source, not merely the unchanged uploaded photo.',
                'Source analysis: '.json_encode(
                    [
                        'title' => $sourceAsset->title,
                        'alt_text' => $sourceAsset->alt_text,
                        'tags' => $sourceAsset->tags,
                        'summary' => $profile['summary'] ?? null,
                        'domain_summary' => $profile['domain_summary'] ?? null,
                        'business_entities' => $profile['business_entities'] ?? [],
                        'business_attributes' => $profile['business_attributes'] ?? [],
                    ],
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
                ),
            ]);
        }

        return implode("\n", array_filter([
            'Create one polished 4:5 organic Instagram carousel slide for a real business.',
            'This slide is part of a four-image set. It must work visually with the other slides while remaining distinct.',
            'Use only the factual business context below as authority.',
            ...$facts,
            'Carousel theme: '.mb_substr(
                trim((string) ($plan['theme'] ?? '')),
                0,
                500,
            ),
            'Carousel continuity: '.mb_substr(
                trim((string) ($plan['continuity'] ?? '')),
                0,
                800,
            ),
            'Slide number: '.(int) ($slide['slide_index'] ?? 0)
                .' of '.count($plan['slides'] ?? []),
            'Slide role: '.trim((string) ($slide['role'] ?? '')),
            'Slide visual direction: '.mb_substr(
                trim((string) ($slide['visual_direction'] ?? '')),
                0,
                1400,
            ),
            'Slide composition: '.mb_substr(
                trim((string) ($slide['composition'] ?? '')),
                0,
                700,
            ),
            'Overall creative angle: '.mb_substr(
                trim((string) $angle),
                0,
                800,
            ),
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
            $sourceReference,
            'Style: premium, realistic, editorial social-media photography; natural believable materials and proportions; modern composition.',
            'Do not render visible words, captions, logos, watermarks, QR codes, UI, price tags, labels, signs created for the image, or brand marks.',
            'Do not fabricate recognizable landmarks, products, flowers, bouquet ingredients, packaging, uniforms, awards, testimonials, celebrities, or official affiliations.',
            'If the direction conflicts with the real source image, preserve the source product and simplify the direction instead of inventing or changing inventory.',
            $feedback,
        ]));
    }

    private function apiKey(): string
    {
        $key = config('social.openai.api_key');

        if (! is_string($key) || trim($key) === '') {
            throw new RuntimeException(
                'OpenAI API key is not configured for Carousel Visual Creator.',
            );
        }

        return $key;
    }

    private function failure(
        string $prefix,
        Response $response,
    ): string {
        $details = array_values(array_filter([
            $response->json('error.code'),
            $response->json('error.type'),
            is_string($response->json('error.message'))
                ? mb_substr(
                    (string) $response->json('error.message'),
                    0,
                    500,
                )
                : null,
        ], static fn ($value): bool =>
            is_string($value) && $value !== ''
        ));

        return $prefix.' (HTTP '.$response->status()
            .($details !== []
                ? ' / '.implode(' / ', $details)
                : '')
            .').';
    }
}
