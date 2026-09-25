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
            ->where('locked_visual_asset_id', $asset)
            ->whereIn('status', [
                'pending',
                'creating_container',
                'waiting_container',
                'publishing',
                'retry_scheduled',
                'reconcile_required',
            ])
            ->firstOrFail();

        $visual = SocialVisualAsset::query()
            ->where('tenant_id', $row->tenant_id)
            ->whereKey($asset)
            ->where('status', 'approved')
            ->whereIn('mime_type', ['image/jpeg', 'video/mp4'])
            ->firstOrFail();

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
