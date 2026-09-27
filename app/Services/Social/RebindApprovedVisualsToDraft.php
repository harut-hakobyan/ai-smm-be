<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialContentCalendarItem;
use App\Models\SocialContentDraft;
use App\Models\SocialVisualAsset;
use App\Models\SocialVisualGenerationRun;
use App\Models\SocialVisualReview;
use App\Models\Tenant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class RebindApprovedVisualsToDraft
{
    /** @return Collection<int,SocialVisualAsset> */
    public function rebind(
        Tenant $tenant,
        SocialContentCalendarItem $item,
        SocialContentDraft $fromDraft,
        SocialContentDraft $toDraft,
    ): Collection {
        if ($fromDraft->tenant_id !== $tenant->id
            || $toDraft->tenant_id !== $tenant->id
            || $item->tenant_id !== $tenant->id) {
            throw new RuntimeException('Visual reuse context does not belong to this tenant.');
        }

        $sourceAssets = $this->sourceBundle(
            $tenant,
            $item,
            $fromDraft,
        );

        if ($sourceAssets->isEmpty()) {
            throw new RuntimeException(
                'Copy revision completed, but there is no approved visual bundle to reuse.',
            );
        }

        return DB::transaction(function () use (
            $tenant,
            $item,
            $fromDraft,
            $toDraft,
            $sourceAssets,
        ): Collection {
            $run = SocialVisualGenerationRun::query()->create([
                'tenant_id' => $tenant->id,
                'calendar_plan_id' => $item->calendar_plan_id,
                'status' => 'completed',
                'request' => [
                    'trigger' => 'approval_copy_revision_visual_rebind',
                    'calendar_item_ids' => [$item->id],
                    'from_draft_id' => $fromDraft->id,
                    'to_draft_id' => $toDraft->id,
                    'image_generation_used' => false,
                ],
                'result' => [
                    'reused_visuals' => $sourceAssets->count(),
                    'image_generation_used' => false,
                ],
                'started_at' => now(),
                'completed_at' => now(),
            ]);

            $clones = collect();
            $map = [];

            foreach ($sourceAssets as $source) {
                $version = (int) SocialVisualAsset::query()
                    ->where('asset_group_uuid', $source->asset_group_uuid)
                    ->max('version') + 1;

                $metadata = is_array($source->metadata)
                    ? $source->metadata
                    : [];

                $clone = SocialVisualAsset::query()->create([
                    'tenant_id' => $tenant->id,
                    'visual_generation_run_id' => $run->id,
                    'calendar_item_id' => $item->id,
                    'social_content_draft_id' => $toDraft->id,
                    'asset_group_uuid' => $source->asset_group_uuid,
                    'supersedes_asset_id' => $source->id,
                    'version' => $version,
                    'status' => 'approved',
                    'asset_type' => $source->asset_type,
                    'purpose' => $source->purpose,
                    'disk' => $source->disk,
                    'path' => $source->path,
                    'mime_type' => $source->mime_type,
                    'width' => $source->width,
                    'height' => $source->height,
                    'bytes' => $source->bytes,
                    'model' => $source->model,
                    'prompt_hash' => $source->prompt_hash,
                    'metadata' => [
                        ...$metadata,
                        'origin' => 'approved_visual_reused_for_copy_revision',
                        'reused_exact_visual' => true,
                        'reused_from_asset_id' => $source->id,
                        'reused_from_draft_id' => $fromDraft->id,
                        'critic_required' => false,
                        'visual_critic_skipped' => true,
                        'visual_critic_skip_reason' =>
                            'Exact previously approved visual bytes reused because Approval feedback changed copy only.',
                    ],
                    'generated_at' => now(),
                    'approved_at' => now(),
                ]);

                $review = $source->review()->first();
                if ($review) {
                    SocialVisualReview::query()->create([
                        'tenant_id' => $tenant->id,
                        'social_visual_asset_id' => $clone->id,
                        'status' => 'approved',
                        'score' => $review->score,
                        'brief_alignment_score' => $review->brief_alignment_score,
                        'factual_visual_safety_score' => $review->factual_visual_safety_score,
                        'brand_fit_score' => $review->brand_fit_score,
                        'platform_fit_score' => $review->platform_fit_score,
                        'text_safety_score' => $review->text_safety_score,
                        'rationale' =>
                            'Reused exact previously approved visual bytes after a copy-only Approval revision. '.$review->rationale,
                        'issues' => [],
                        'suggestions' => [],
                    ]);
                }

                $clones->push($clone);
                $map[(int) $source->id] = (int) $clone->id;
            }

            foreach ($clones as $clone) {
                $metadata = is_array($clone->metadata)
                    ? $clone->metadata
                    : [];

                if (is_array($metadata['carousel_asset_ids'] ?? null)) {
                    $metadata['carousel_asset_ids'] = collect(
                        $metadata['carousel_asset_ids'],
                    )
                        ->map(static fn ($id): int =>
                            (int) ($map[(int) $id] ?? (int) $id)
                        )
                        ->values()
                        ->all();

                    $clone->forceFill(['metadata' => $metadata])->save();
                }
            }

            return $clones
                ->map(static fn (SocialVisualAsset $asset): SocialVisualAsset =>
                    $asset->refresh()
                )
                ->values();
        });
    }

    /** @return Collection<int,SocialVisualAsset> */
    private function sourceBundle(
        Tenant $tenant,
        SocialContentCalendarItem $item,
        SocialContentDraft $draft,
    ): Collection {
        $query = SocialVisualAsset::query()
            ->where('tenant_id', $tenant->id)
            ->where('calendar_item_id', $item->id)
            ->where('social_content_draft_id', $draft->id)
            ->where('status', 'approved');

        if ($draft->content_type !== 'carousel') {
            $latest = $query->latest('id')->first();

            return $latest ? collect([$latest]) : collect();
        }

        $cover = (clone $query)
            ->where('purpose', 'carousel_cover')
            ->latest('id')
            ->first();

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

        if ($ids->count() !== 4) {
            return collect([$cover]);
        }

        return SocialVisualAsset::query()
            ->where('tenant_id', $tenant->id)
            ->where('calendar_item_id', $item->id)
            ->where('social_content_draft_id', $draft->id)
            ->whereIn('id', $ids->all())
            ->where('status', 'approved')
            ->get()
            ->sortBy(static fn (SocialVisualAsset $asset): int =>
                (int) ($asset->metadata['slide_index'] ?? 0)
            )
            ->values();
    }
}
