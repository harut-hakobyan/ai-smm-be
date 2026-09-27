<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialContentCalendarItem;
use App\Models\SocialContentDraft;
use App\Models\SocialVisualAsset;
use App\Models\Tenant;
use Illuminate\Support\Collection;
use RuntimeException;

final class ReuseApprovalVisualBundle
{
    public function reuse(
        Tenant $tenant,
        SocialContentCalendarItem $item,
        SocialContentDraft $oldDraft,
        SocialContentDraft $newDraft,
    ): SocialVisualAsset {
        if ($item->tenant_id !== $tenant->id
            || $oldDraft->tenant_id !== $tenant->id
            || $newDraft->tenant_id !== $tenant->id) {
            throw new RuntimeException(
                'Visual reuse failed tenant isolation.',
            );
        }

        $purpose = match ($oldDraft->content_type) {
            'story' => 'story_image',
            'story_video' => 'story_video',
            'reel' => 'reel',
            'carousel' => 'carousel_cover',
            default => 'post_image',
        };

        $representative = SocialVisualAsset::query()
            ->where('tenant_id', $tenant->id)
            ->where('calendar_item_id', $item->id)
            ->where('social_content_draft_id', $oldDraft->id)
            ->where('status', 'approved')
            ->where('purpose', $purpose)
            ->latest('id')
            ->first();

        if (! $representative) {
            throw new RuntimeException(
                'No approved visual exists to reuse for the copy-only revision.',
            );
        }

        if ($oldDraft->content_type !== 'carousel') {
            return $this->cloneAsset(
                $tenant,
                $representative,
                $newDraft,
                [],
            );
        }

        $metadata = is_array($representative->metadata)
            ? $representative->metadata
            : [];
        $manifestIds = collect($metadata['carousel_asset_ids'] ?? [])
            ->filter(static fn ($value): bool => is_numeric($value))
            ->map('intval')
            ->unique()
            ->values();

        if ($manifestIds->count() !== 4) {
            throw new RuntimeException(
                'The approved carousel visual bundle is incomplete.',
            );
        }

        /** @var Collection<int,SocialVisualAsset> $sourceAssets */
        $sourceAssets = SocialVisualAsset::query()
            ->where('tenant_id', $tenant->id)
            ->where('calendar_item_id', $item->id)
            ->where('social_content_draft_id', $oldDraft->id)
            ->whereIn('id', $manifestIds->all())
            ->where('status', 'approved')
            ->get()
            ->sortBy(static fn (SocialVisualAsset $asset): int =>
                (int) (($asset->metadata['slide_index'] ?? 0))
            )
            ->values();

        if ($sourceAssets->count() !== 4) {
            throw new RuntimeException(
                'The approved carousel visual bundle cannot be reused safely.',
            );
        }

        $clones = collect();

        foreach ($sourceAssets as $source) {
            $clones->push(
                $this->cloneAsset(
                    $tenant,
                    $source,
                    $newDraft,
                    [],
                ),
            );
        }

        $newIds = $clones->pluck('id')->map('intval')->values()->all();

        foreach ($clones as $clone) {
            $cloneMetadata = is_array($clone->metadata)
                ? $clone->metadata
                : [];

            $clone->forceFill([
                'metadata' => [
                    ...$cloneMetadata,
                    'carousel_asset_ids' => $newIds,
                ],
            ])->save();
        }

        /** @var SocialVisualAsset|null $cover */
        $cover = $clones->first(
            static fn (SocialVisualAsset $asset): bool =>
                $asset->purpose === 'carousel_cover',
        );

        if (! $cover) {
            throw new RuntimeException(
                'The reused carousel bundle has no cover asset.',
            );
        }

        return $cover->refresh();
    }

    /**
     * @param array<string,mixed> $metadataOverrides
     */
    private function cloneAsset(
        Tenant $tenant,
        SocialVisualAsset $source,
        SocialContentDraft $newDraft,
        array $metadataOverrides,
    ): SocialVisualAsset {
        $version = (int) SocialVisualAsset::query()
            ->where('tenant_id', $tenant->id)
            ->where('asset_group_uuid', $source->asset_group_uuid)
            ->max('version') + 1;

        $metadata = is_array($source->metadata)
            ? $source->metadata
            : [];

        return SocialVisualAsset::query()->create([
            'tenant_id' => $tenant->id,
            'visual_generation_run_id' => $source->visual_generation_run_id,
            'calendar_item_id' => $source->calendar_item_id,
            'social_content_draft_id' => $newDraft->id,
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
                ...$metadataOverrides,
                'reused_for_copy_revision' => true,
                'reused_from_visual_asset_id' => $source->id,
                'visual_critic_skipped' => true,
                'visual_critic_skip_reason' =>
                    'The visual pixels are unchanged from the previously approved asset; only copy was revised.',
            ],
            'generated_at' => $source->generated_at ?? now(),
            'approved_at' => now(),
        ]);
    }
}
