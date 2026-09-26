<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialContentCalendarItem;
use App\Models\SocialContentDraft;
use App\Models\SocialVisualAsset;
use App\Models\Tenant;
use Illuminate\Support\Collection;
use RuntimeException;

final class ValidateTenantPublishableVisual
{
    /**
     * @return array{
     *   content_type:string,
     *   representative_asset_id:int,
     *   asset_ids:list<int>,
     *   carousel_set_uuid:?string
     * }
     */
    public function validate(
        Tenant $tenant,
        SocialContentCalendarItem $item,
        SocialContentDraft $draft,
        SocialVisualAsset $visual,
    ): array {
        if ($item->tenant_id !== $tenant->id
            || $draft->tenant_id !== $tenant->id
            || $visual->tenant_id !== $tenant->id) {
            throw new RuntimeException(
                'Publishable visual validation failed tenant isolation.',
            );
        }

        if ($draft->id !== $item->social_content_draft_id
            || $visual->calendar_item_id !== $item->id
            || $visual->social_content_draft_id !== $draft->id
            || $draft->status !== 'approved'
            || $visual->status !== 'approved') {
            throw new RuntimeException(
                'The selected visual is not approved for this exact calendar draft.',
            );
        }

        return match ($draft->content_type) {
            'photo' => $this->photo($visual),
            'story' => $this->story($visual),
            'story_video' => $this->storyVideo($visual),
            'reel' => $this->reel($visual),
            'carousel' => $this->carousel(
                $tenant,
                $item,
                $draft,
                $visual,
            ),
            default => throw new RuntimeException(
                'Unsupported publishable content type: '.$draft->content_type,
            ),
        };
    }

    /** @return array<string,mixed> */
    private function photo(SocialVisualAsset $visual): array
    {
        if ($visual->asset_type !== 'image'
            || $visual->purpose !== 'post_image'
            || $visual->mime_type !== 'image/jpeg') {
            throw new RuntimeException(
                'Photo approval requires the approved JPEG post image.',
            );
        }

        return [
            'content_type' => 'photo',
            'representative_asset_id' => $visual->id,
            'asset_ids' => [$visual->id],
            'carousel_set_uuid' => null,
        ];
    }

    /** @return array<string,mixed> */
    private function story(SocialVisualAsset $visual): array
    {
        if ($visual->asset_type !== 'image'
            || $visual->purpose !== 'story_image'
            || $visual->mime_type !== 'image/jpeg'
            || (int) $visual->height <= (int) $visual->width) {
            throw new RuntimeException(
                'Story approval requires the approved vertical JPEG Story image.',
            );
        }

        return [
            'content_type' => 'story',
            'representative_asset_id' => $visual->id,
            'asset_ids' => [$visual->id],
            'carousel_set_uuid' => null,
        ];
    }

    /** @return array<string,mixed> */
    private function storyVideo(SocialVisualAsset $visual): array
    {
        if ($visual->asset_type !== 'video'
            || $visual->purpose !== 'story_video'
            || $visual->mime_type !== 'video/mp4'
            || (int) $visual->height <= (int) $visual->width) {
            throw new RuntimeException(
                'Video Story approval requires the approved vertical MP4 Story video.',
            );
        }

        return [
            'content_type' => 'story_video',
            'representative_asset_id' => $visual->id,
            'asset_ids' => [$visual->id],
            'carousel_set_uuid' => null,
        ];
    }

    /** @return array<string,mixed> */
    private function reel(SocialVisualAsset $visual): array
    {
        if ($visual->asset_type !== 'video'
            || $visual->purpose !== 'reel'
            || $visual->mime_type !== 'video/mp4') {
            throw new RuntimeException(
                'Reel approval requires the approved MP4 Reel asset.',
            );
        }

        return [
            'content_type' => 'reel',
            'representative_asset_id' => $visual->id,
            'asset_ids' => [$visual->id],
            'carousel_set_uuid' => null,
        ];
    }

    /** @return array<string,mixed> */
    private function carousel(
        Tenant $tenant,
        SocialContentCalendarItem $item,
        SocialContentDraft $draft,
        SocialVisualAsset $cover,
    ): array {
        if ($cover->asset_type !== 'image'
            || $cover->purpose !== 'carousel_cover'
            || $cover->mime_type !== 'image/jpeg') {
            throw new RuntimeException(
                'Carousel approval requires the approved carousel cover.',
            );
        }

        $metadata = is_array($cover->metadata)
            ? $cover->metadata
            : [];
        $setUuid = $metadata['carousel_set_uuid'] ?? null;
        $assetIds = collect($metadata['carousel_asset_ids'] ?? [])
            ->filter(static fn ($value): bool => is_numeric($value))
            ->map('intval')
            ->unique()
            ->values();

        if (! is_string($setUuid)
            || trim($setUuid) === ''
            || $assetIds->count() !== 4
            || ! $assetIds->contains($cover->id)) {
            throw new RuntimeException(
                'Carousel approval requires a valid four-slide manifest.',
            );
        }

        /** @var Collection<int,SocialVisualAsset> $assets */
        $assets = SocialVisualAsset::query()
            ->where('tenant_id', $tenant->id)
            ->where('calendar_item_id', $item->id)
            ->where('social_content_draft_id', $draft->id)
            ->whereIn('id', $assetIds->all())
            ->where('status', 'approved')
            ->where('asset_type', 'image')
            ->where('mime_type', 'image/jpeg')
            ->get()
            ->filter(static function (SocialVisualAsset $asset) use ($setUuid): bool {
                $metadata = is_array($asset->metadata)
                    ? $asset->metadata
                    : [];

                return ($metadata['carousel_set_uuid'] ?? null) === $setUuid;
            })
            ->sortBy(static fn (SocialVisualAsset $asset): int =>
                (int) (($asset->metadata['slide_index'] ?? 0))
            )
            ->values();

        if ($assets->count() !== 4) {
            throw new RuntimeException(
                'Carousel approval requires all four slides to be approved.',
            );
        }

        $indexes = $assets
            ->map(static fn (SocialVisualAsset $asset): int =>
                (int) (($asset->metadata['slide_index'] ?? 0))
            )
            ->values()
            ->all();

        if ($indexes !== [1, 2, 3, 4]) {
            throw new RuntimeException(
                'Carousel approval requires exactly slides 1 through 4.',
            );
        }

        if ($assets->first()?->id !== $cover->id
            || $assets->first()?->purpose !== 'carousel_cover'
            || $assets->skip(1)->contains(
                static fn (SocialVisualAsset $asset): bool =>
                    $asset->purpose !== 'carousel_slide',
            )) {
            throw new RuntimeException(
                'Carousel approval requires one cover followed by three carousel slides.',
            );
        }

        return [
            'content_type' => 'carousel',
            'representative_asset_id' => $cover->id,
            'asset_ids' => $assets->pluck('id')->map('intval')->values()->all(),
            'carousel_set_uuid' => $setUuid,
        ];
    }
}
