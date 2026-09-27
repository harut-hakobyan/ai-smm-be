<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialContentCalendarPlan;
use App\Models\SocialVisualAsset;
use App\Models\SocialVisualGenerationRun;
use App\Models\Tenant;
use Illuminate\Support\Collection;
use Throwable;

final class RunVisualAssetPipeline
{
    public function __construct(
        private readonly GenerateTenantVisualAsset $creator,
        private readonly ReviewTenantVisualAsset $critic,
        private readonly GenerateTenantCarouselAssets $carouselCreator,
        private readonly GenerateTenantReelAsset $reelCreator,
        private readonly ReviewTenantReelAsset $reelCritic,
        private readonly RenderStoryOverlayAsset $storyOverlayRenderer,
        private readonly GenerateAiComposedStoryAsset $aiStoryCompositor,
        private readonly ResolveTenantSmmCapabilities $capabilities,
    ) {
    }

    public function run(
        Tenant $tenant,
        SocialContentCalendarPlan $plan,
        SocialVisualGenerationRun $run,
    ): SocialVisualGenerationRun {
        $run->forceFill([
            'status' => 'running',
            'started_at' => now(),
            'error' => null,
        ])->save();

        try {
            $plan->loadMissing(['items.draft.review']);
            $latestAssets = collect();
            $storyOverlayMode = $this->storyOverlayMode($run);
            $storyVisualMode = $this->storyVisualMode($run);
            $allowAiStoryImages = $this->allowAiStoryImages($run);
            $request = is_array($run->request) ? $run->request : [];
            $forceRegenerate = (bool) ($request['force_regenerate'] ?? false);
            $revisionFeedback = is_array($request['revision_feedback'] ?? null)
                ? $request['revision_feedback']
                : [];
            $supersedesDraftId = is_numeric($request['supersedes_visual_draft_id'] ?? null)
                ? (int) $request['supersedes_visual_draft_id']
                : null;
            $requestedItemIds = collect(
                $request['calendar_item_ids'] ?? [],
            )
                ->filter(static fn ($value): bool => is_numeric($value))
                ->map('intval')
                ->unique()
                ->values();
            $items = $requestedItemIds->isEmpty()
                ? $plan->items
                : $plan->items->whereIn('id', $requestedItemIds->all())->values();

            foreach ($items as $item) {
                $draft = $item->draft;

                if (! $draft || $draft->status !== 'approved') {
                    continue;
                }

                if ($draft->content_type === 'carousel') {
                    $existingCover = $this->approvedCarouselCover(
                        $tenant,
                        (int) $item->id,
                        (int) $draft->id,
                    );

                    if ($existingCover && ! $forceRegenerate) {
                        $latestAssets->push($existingCover);
                        continue;
                    }

                    $previousCarouselAssets = $forceRegenerate
                        ? $this->previousCarouselAssets(
                            $tenant,
                            (int) $item->id,
                            $supersedesDraftId ?? (int) $draft->id,
                        )
                        : null;

                    $carouselAssets = $this->carouselCreator->generate(
                        $tenant,
                        $item,
                        $run,
                        $previousCarouselAssets,
                        $revisionFeedback,
                    );

                    $reviewState = $this->reviewCarouselSet(
                        $tenant,
                        $carouselAssets,
                    );
                    $cover = $this->finalizeCarouselSet($carouselAssets);
                    $currentAssets = $carouselAssets;
                    $maxRevisions = max(
                        0,
                        min(
                            3,
                            (int) config('social.openai.visual.max_revisions', 2),
                        ),
                    );
                    $revisionAttempt = 0;

                    while (($reviewState['needs_revision']
                        || $reviewState['rejected'])
                        && $revisionAttempt < $maxRevisions) {
                        $revisionAttempt++;
                        $feedback = [
                            ...$revisionFeedback,
                            ...$reviewState['feedback'],
                            'revision_attempt' => $revisionAttempt,
                            'max_revisions' => $maxRevisions,
                        ];

                        $currentAssets = $this->carouselCreator->generate(
                            $tenant,
                            $item,
                            $run,
                            $currentAssets,
                            $feedback,
                        );

                        $reviewState = $this->reviewCarouselSet(
                            $tenant,
                            $currentAssets,
                        );
                        $cover = $this->finalizeCarouselSet(
                            $currentAssets,
                        );
                    }

                    $latestAssets->push($cover);
                    continue;
                }

                $existingApproved = SocialVisualAsset::query()
                    ->where('tenant_id', $tenant->id)
                    ->where('calendar_item_id', $item->id)
                    ->where('social_content_draft_id', $draft->id)
                    ->where('status', 'approved')
                    ->latest('version')
                    ->first();

                if ($existingApproved && ! $forceRegenerate) {
                    $latestAssets->push($existingApproved);
                    continue;
                }

                $supersedesAsset = $forceRegenerate
                    ? SocialVisualAsset::query()
                        ->where('tenant_id', $tenant->id)
                        ->where('calendar_item_id', $item->id)
                        ->where(
                            'social_content_draft_id',
                            $supersedesDraftId ?? $draft->id,
                        )
                        ->where('status', 'approved')
                        ->latest('version')
                        ->first()
                    : null;

                $shortVideo = in_array(
                    $draft->content_type,
                    ['reel', 'story_video'],
                    true,
                );

                if ($shortVideo) {
                    $asset = $this->reelCreator->generate(
                        $tenant,
                        $item,
                        $run,
                        $supersedesAsset,
                        $revisionFeedback,
                    );
                    $review = $this->reelCritic->review($tenant, $asset);
                } else {
                    $asset = $this->creator->generate(
                        $tenant,
                        $item,
                        $run,
                        $supersedesAsset,
                        $revisionFeedback,
                    );

                    if ($draft->content_type === 'story') {
                        if ($allowAiStoryImages
                            && $storyVisualMode === 'ai_full_creative') {
                            $asset = $this->aiStoryCompositor->generate(
                                $tenant,
                                $asset,
                                $storyOverlayMode,
                            );
                        } else {
                            $asset = $this->storyOverlayRenderer->render(
                                $tenant,
                                $asset,
                                $storyOverlayMode,
                                false,
                                false,
                            );
                        }
                    }

                    if ($this->requiresAiVisualCritic($asset)) {
                        $review = $this->critic->review($tenant, $asset);
                    } else {
                        $asset = $this->approveWithoutAiVisualCritic($asset);
                        $review = null;
                    }
                }
                $latest = $asset->refresh();

                $maxRevisions = $draft->content_type === 'story'
                    ? max(
                        0,
                        min(
                            1,
                            (int) config(
                                'social.openai.visual.story_max_ai_revisions',
                                1,
                            ),
                        ),
                    )
                    : max(
                        0,
                        min(
                            3,
                            (int) config(
                                'social.openai.visual.max_revisions',
                                2,
                            ),
                        ),
                    );
                $revisionAttempt = 0;

                while ($review !== null
                    && in_array(
                        $review->status,
                        ['needs_revision', 'rejected'],
                        true,
                    )
                    && $revisionAttempt < $maxRevisions) {
                    $revisionAttempt++;
                    $feedback = [
                        ...$revisionFeedback,
                        'revision_attempt' => $revisionAttempt,
                        'max_revisions' => $maxRevisions,
                        'rationale' => $review->rationale,
                        'issues' => $review->issues ?? [],
                        'suggestions' => $review->suggestions ?? [],
                        'scores' => [
                            'overall' => $review->score,
                            'brief_alignment' => $review->brief_alignment_score,
                            'factual_visual_safety' => $review->factual_visual_safety_score,
                            'brand_fit' => $review->brand_fit_score,
                            'platform_fit' => $review->platform_fit_score,
                            'text_safety' => $review->text_safety_score,
                        ],
                    ];

                    if ($shortVideo) {
                        $latest = $this->reelCreator->generate(
                            $tenant,
                            $item,
                            $run,
                            $latest,
                            $feedback,
                        );
                        $review = $this->reelCritic->review($tenant, $latest);
                    } else {
                        $latest = $this->creator->generate(
                            $tenant,
                            $item,
                            $run,
                            $latest,
                            $feedback,
                        );

                        if ($draft->content_type === 'story') {
                            if ($allowAiStoryImages
                                && $storyVisualMode === 'ai_full_creative') {
                                $latest = $this->aiStoryCompositor->generate(
                                    $tenant,
                                    $latest,
                                    $storyOverlayMode,
                                );
                            } else {
                                $latest = $this->storyOverlayRenderer->render(
                                    $tenant,
                                    $latest,
                                    $storyOverlayMode,
                                    false,
                                    false,
                                );
                            }
                        }

                        if ($this->requiresAiVisualCritic($latest)) {
                            $review = $this->critic->review($tenant, $latest);
                        } else {
                            $latest = $this->approveWithoutAiVisualCritic(
                                $latest,
                            );
                            $review = null;
                        }
                    }

                    $latest = $latest->refresh();
                }

                $latestAssets->push($latest);
            }

            $resolved = $this->capabilities->resolve($tenant);
            $summary = $this->summary($latestAssets, $resolved);

            $run->forceFill([
                'status' => 'completed',
                'result' => $summary,
                'completed_at' => now(),
            ])->save();

            return $run->refresh();
        } catch (Throwable $exception) {
            $run->forceFill([
                'status' => 'failed',
                'error' => mb_substr($exception->getMessage(), 0, 4000),
                'completed_at' => now(),
            ])->save();

            throw $exception;
        }
    }

    private function storyVisualMode(
        SocialVisualGenerationRun $run,
    ): string {
        $request = is_array($run->request) ? $run->request : [];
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

    private function allowAiStoryImages(
        SocialVisualGenerationRun $run,
    ): bool {
        $request = is_array($run->request) ? $run->request : [];

        if (array_key_exists('allow_ai_story_images', $request)) {
            return (bool) $request['allow_ai_story_images'];
        }

        return ($request['story_rendering_mode'] ?? null)
            === 'ai_full_creative'
            && (bool) ($request['allow_ai_images'] ?? true);
    }

    private function storyOverlayMode(SocialVisualGenerationRun $run): string
    {
        $request = is_array($run->request) ? $run->request : [];
        $mode = $request['story_overlay_mode'] ?? 'auto';

        return in_array($mode, BuildStoryOverlayPlan::MODES, true)
            ? (string) $mode
            : 'auto';
    }

    /** @return Collection<int,SocialVisualAsset> */
    private function previousCarouselAssets(
        Tenant $tenant,
        int $calendarItemId,
        int $draftId,
    ): Collection {
        $cover = $this->approvedCarouselCover(
            $tenant,
            $calendarItemId,
            $draftId,
        );

        if (! $cover) {
            return collect();
        }

        $ids = collect(
            is_array($cover->metadata)
                ? ($cover->metadata['carousel_asset_ids'] ?? [])
                : [],
        )
            ->filter(static fn ($value): bool => is_numeric($value))
            ->map('intval')
            ->values();

        if ($ids->isEmpty()) {
            return collect([$cover]);
        }

        return SocialVisualAsset::query()
            ->where('tenant_id', $tenant->id)
            ->where('calendar_item_id', $calendarItemId)
            ->where('social_content_draft_id', $draftId)
            ->whereIn('id', $ids->all())
            ->where('status', 'approved')
            ->get()
            ->sortBy(static fn (SocialVisualAsset $asset): int =>
                (int) ($asset->metadata['slide_index'] ?? 0)
            )
            ->values();
    }

    private function approvedCarouselCover(
        Tenant $tenant,
        int $calendarItemId,
        int $draftId,
    ): ?SocialVisualAsset {
        $covers = SocialVisualAsset::query()
            ->where('tenant_id', $tenant->id)
            ->where('calendar_item_id', $calendarItemId)
            ->where('social_content_draft_id', $draftId)
            ->where('purpose', 'carousel_cover')
            ->where('status', 'approved')
            ->latest('id')
            ->get();

        foreach ($covers as $cover) {
            $ids = collect(
                is_array($cover->metadata)
                    ? ($cover->metadata['carousel_asset_ids'] ?? [])
                    : [],
            )
                ->filter(static fn ($value): bool => is_numeric($value))
                ->map('intval')
                ->values();

            if ($ids->count() !== 4) {
                continue;
            }

            $setUuid = is_array($cover->metadata)
                ? ($cover->metadata['carousel_set_uuid'] ?? null)
                : null;

            $valid = SocialVisualAsset::query()
                ->where('tenant_id', $tenant->id)
                ->where('calendar_item_id', $calendarItemId)
                ->where('social_content_draft_id', $draftId)
                ->whereIn('id', $ids->all())
                ->where('status', 'approved')
                ->get()
                ->filter(static fn (SocialVisualAsset $asset): bool =>
                    is_string($setUuid)
                    && $setUuid !== ''
                    && ($asset->metadata['carousel_set_uuid'] ?? null) === $setUuid
                );

            if ($valid->count() === 4) {
                return $cover;
            }
        }

        return null;
    }

    /**
     * @param Collection<int,SocialVisualAsset> $assets
     * @return array{needs_revision:bool,rejected:bool,feedback:array<string,mixed>}
     */
    private function reviewCarouselSet(
        Tenant $tenant,
        Collection $assets,
    ): array {
        $rows = collect();

        foreach ($assets as $asset) {
            if (! $this->requiresAiVisualCritic($asset)) {
                $asset = $this->approveWithoutAiVisualCritic($asset);

                $rows->push([
                    'slide_index' => (int) ($asset->metadata['slide_index'] ?? 0),
                    'asset_id' => $asset->id,
                    'status' => 'approved',
                    'rationale' => 'Direct real Media Library slide; AI Visual Critic skipped.',
                    'issues' => [],
                    'suggestions' => [],
                    'scores' => [],
                ]);

                continue;
            }

            $review = $this->critic->review($tenant, $asset);

            $rows->push([
                'slide_index' => (int) ($asset->metadata['slide_index'] ?? 0),
                'asset_id' => $asset->id,
                'status' => $review->status,
                'rationale' => $review->rationale,
                'issues' => $review->issues ?? [],
                'suggestions' => $review->suggestions ?? [],
                'scores' => [
                    'overall' => $review->score,
                    'brief_alignment' => $review->brief_alignment_score,
                    'factual_visual_safety' => $review->factual_visual_safety_score,
                    'brand_fit' => $review->brand_fit_score,
                    'platform_fit' => $review->platform_fit_score,
                    'text_safety' => $review->text_safety_score,
                ],
            ]);
        }

        return [
            'needs_revision' => $rows->contains(
                static fn (array $row): bool =>
                    $row['status'] === 'needs_revision',
            ),
            'rejected' => $rows->contains(
                static fn (array $row): bool =>
                    $row['status'] === 'rejected',
            ),
            'feedback' => [
                'scope' => 'carousel_set',
                'slides' => $rows
                    ->whereIn('status', ['needs_revision', 'rejected'])
                    ->values()
                    ->all(),
            ],
        ];
    }

    private function requiresAiVisualCritic(
        SocialVisualAsset $asset,
    ): bool {
        $metadata = is_array($asset->metadata)
            ? $asset->metadata
            : [];

        return ($metadata['critic_required'] ?? true) !== false;
    }

    private function approveWithoutAiVisualCritic(
        SocialVisualAsset $asset,
    ): SocialVisualAsset {
        $metadata = is_array($asset->metadata)
            ? $asset->metadata
            : [];

        $asset->forceFill([
            'status' => 'approved',
            'approved_at' => now(),
            'metadata' => [
                ...$metadata,
                'visual_critic_skipped' => true,
                'visual_critic_skip_reason' =>
                    'Unmodified real Media Library image; no AI image generation/edit was used.',
            ],
        ])->save();

        return $asset->refresh();
    }

    /**
     * @param Collection<int,SocialVisualAsset> $assets
     */
    private function finalizeCarouselSet(
        Collection $assets,
    ): SocialVisualAsset {
        $fresh = $assets
            ->map(static fn (SocialVisualAsset $asset): SocialVisualAsset =>
                $asset->refresh()
            )
            ->sortBy(static fn (SocialVisualAsset $asset): int =>
                (int) ($asset->metadata['slide_index'] ?? 0)
            )
            ->values();

        /** @var SocialVisualAsset|null $cover */
        $cover = $fresh->first(
            static fn (SocialVisualAsset $asset): bool =>
                $asset->purpose === 'carousel_cover',
        );

        if (! $cover) {
            throw new \RuntimeException(
                'Carousel set is missing its representative cover asset.',
            );
        }

        $allApproved = $fresh->count() === 4
            && $fresh->every(
                static fn (SocialVisualAsset $asset): bool =>
                    $asset->status === 'approved',
            );

        if ($allApproved) {
            return $cover;
        }

        $status = $fresh->contains(
            static fn (SocialVisualAsset $asset): bool =>
                $asset->status === 'rejected',
        )
            ? 'rejected'
            : 'needs_revision';

        $cover->forceFill([
            'status' => $status,
            'approved_at' => null,
        ])->save();

        return $cover->refresh();
    }

    /**
     * @param Collection<int,SocialVisualAsset> $assets
     * @return array<string,mixed>
     */
    private function summary(
        Collection $assets,
        array $resolved,
    ): array {
        return [
            'assets' => $assets->count(),
            'approved' => $assets->where('status', 'approved')->count(),
            'needs_revision' => $assets->where('status', 'needs_revision')->count(),
            'rejected' => $assets->where('status', 'rejected')->count(),
            'latest_asset_ids' => $assets->pluck('id')->map('intval')->values()->all(),
            'mode' => $resolved['mode'],
            'shadow_mode' => in_array($resolved['mode'], ['manual', 'draft'], true),
            'publishing_allowed' => $resolved['approved_publishing_allowed'],
        ];
    }
}
