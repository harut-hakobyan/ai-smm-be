<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialContentCalendarItem;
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

        $previous = $supersedes ?? collect();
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

            foreach ($created as $asset) {
                $metadata = is_array($asset->metadata)
                    ? $asset->metadata
                    : [];

                $asset->forceFill([
                    'metadata' => [
                        ...$metadata,
                        'carousel_asset_ids' => $assetIds,
                    ],
                ])->save();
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
    ): SocialVisualAsset {
        $draft = $calendarItem->draft;

        $model = (string) config(
            'social.openai.visual.image_model',
            'gpt-image-2.5-sunburst',
        );
        $quality = (string) config('social.openai.visual.quality', 'medium');
        $size = '1024x1280';

        $source = is_array($draft->source_snapshot)
            ? $draft->source_snapshot
            : [];
        $businessFacts = is_array($source['business_facts'] ?? null)
            ? $source['business_facts']
            : [];

        $prompt = $this->prompt(
            $draft->visual_brief,
            $draft->angle,
            $draft->target_audience,
            $businessFacts,
            $plan,
            $slide,
            $revisionFeedback,
        );

        $response = Http::withToken($this->apiKey())
            ->acceptJson()
            ->connectTimeout(10)
            ->timeout(180)
            ->post('https://api.openai.com/v1/images/generations', [
                'model' => $model,
                'prompt' => $prompt,
                'size' => $size,
                'quality' => $quality,
                'background' => 'opaque',
                'output_format' => 'jpeg',
                'output_compression' => 90,
                'user' => 'tenant-'.$tenant->id,
            ]);

        if (! $response->successful()) {
            throw new RuntimeException(
                $this->failure(
                    'Carousel Visual Creator image generation failed',
                    $response,
                ),
            );
        }

        $encoded = $response->json('data.0.b64_json');

        if (! is_string($encoded) || $encoded === '') {
            throw new RuntimeException(
                'Carousel Visual Creator returned no image bytes.',
            );
        }

        $bytes = base64_decode($encoded, true);

        if (! is_string($bytes) || strlen($bytes) < 1024) {
            throw new RuntimeException(
                'Carousel Visual Creator returned invalid image bytes.',
            );
        }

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
                'model' => mb_substr($model, 0, 100),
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
                    'revision' => $supersedes !== null,
                    'revision_feedback' => $revisionFeedback,
                    'revised_prompt' => $response->json('data.0.revised_prompt'),
                    'visual_brief' => $draft->visual_brief,
                ],
                'generated_at' => now(),
            ]);
        } catch (Throwable $exception) {
            $disk->delete($path);

            throw $exception;
        }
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
            'Style: premium, realistic, editorial social-media photography; natural believable materials and proportions; modern composition.',
            'Do not render visible words, captions, logos, watermarks, QR codes, UI, price tags, labels, signs created for the image, or brand marks.',
            'Do not fabricate recognizable landmarks, products, uniforms, awards, testimonials, celebrities, or official affiliations.',
            'If the direction is too specific for the verified facts, make the scene more generic instead of inventing facts.',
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
