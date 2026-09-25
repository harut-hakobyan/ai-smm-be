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
        private readonly GenerateTenantReelAsset $reelCreator,
        private readonly ReviewTenantReelAsset $reelCritic,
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

            foreach ($plan->items as $item) {
                $draft = $item->draft;

                if (! $draft || $draft->status !== 'approved') {
                    continue;
                }

                $existingApproved = SocialVisualAsset::query()
                    ->where('tenant_id', $tenant->id)
                    ->where('calendar_item_id', $item->id)
                    ->where('social_content_draft_id', $draft->id)
                    ->where('status', 'approved')
                    ->latest('version')
                    ->first();

                if ($existingApproved) {
                    $latestAssets->push($existingApproved);
                    continue;
                }

                if ($draft->content_type === 'reel') {
                    $asset = $this->reelCreator->generate($tenant, $item, $run);
                    $review = $this->reelCritic->review($tenant, $asset);
                } else {
                    $asset = $this->creator->generate($tenant, $item, $run);
                    $review = $this->critic->review($tenant, $asset);
                }
                $latest = $asset->refresh();

                if ($review->status === 'needs_revision') {
                    $feedback = [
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

                    if ($draft->content_type === 'reel') {
                        $latest = $this->reelCreator->generate(
                            $tenant,
                            $item,
                            $run,
                            $asset,
                            $feedback,
                        );
                        $this->reelCritic->review($tenant, $latest);
                    } else {
                        $latest = $this->creator->generate(
                            $tenant,
                            $item,
                            $run,
                            $asset,
                            $feedback,
                        );
                        $this->critic->review($tenant, $latest);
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
