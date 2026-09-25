<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\SocialPublication;
use App\Models\SocialVisualAsset;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class InstagramPublishAssetController extends Controller
{
    public function show(
        int $publication,
        int $asset,
    ): StreamedResponse {
        $row = SocialPublication::query()
            ->whereKey($publication)
            ->whereIn('status', [
                'pending',
                'creating_container',
                'waiting_container',
                'publishing',
                'retry_scheduled',
                'reconcile_required',
            ])
            ->with('lockedVisualAsset')
            ->firstOrFail();

        $locked = $row->lockedVisualAsset;
        abort_unless($locked !== null, 404);

        $allowedAssetIds = collect([$row->locked_visual_asset_id]);

        if ($locked->purpose === 'carousel_cover') {
            $allowedAssetIds = collect(
                is_array($locked->metadata)
                    ? ($locked->metadata['carousel_asset_ids'] ?? [])
                    : [],
            )
                ->filter(static fn ($value): bool => is_numeric($value))
                ->map('intval')
                ->values();
        }

        abort_unless(
            $allowedAssetIds->contains(static fn (int $id): bool => $id === $asset),
            404,
        );

        $visual = SocialVisualAsset::query()
            ->where('tenant_id', $row->tenant_id)
            ->where('calendar_item_id', $row->calendar_item_id)
            ->where('social_content_draft_id', $row->locked_draft_id)
            ->whereKey($asset)
            ->where('status', 'approved')
            ->whereIn('mime_type', ['image/jpeg', 'video/mp4'])
            ->firstOrFail();

        if ($asset !== (int) $row->locked_visual_asset_id) {
            abort_unless($locked->purpose === 'carousel_cover', 404);
            abort_unless($visual->mime_type === 'image/jpeg', 404);
            abort_unless(
                ($visual->metadata['carousel_set_uuid'] ?? null)
                    === ($locked->metadata['carousel_set_uuid'] ?? null),
                404,
            );
        }

        $disk = Storage::disk($visual->disk);
        abort_unless($disk->exists($visual->path), 404);

        return $disk->response(
            $visual->path,
            null,
            [
                'Content-Type' => $visual->mime_type,
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }
}
