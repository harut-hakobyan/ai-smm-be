<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\SocialConnection;
use App\Models\Tenant;
use App\Services\Social\InstagramSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class InstagramSyncController extends Controller
{
    public function sync(
        Request $request,
        Tenant $tenant,
        int $connection,
        InstagramSyncService $service,
    ): JsonResponse {
        $this->ensureCanManageConnections($request, $tenant);

        $socialConnection = $this->instagramConnection($tenant, $connection);
        $result = $service->sync($socialConnection);

        return response()->json([
            'data' => [
                'connection' => $socialConnection->fresh(),
                'profile' => $result['profile'],
                'synced_media' => $result['synced_media'],
                'media' => $this->latestMedia($socialConnection),
            ],
        ]);
    }

    public function media(Tenant $tenant, int $connection): JsonResponse
    {
        $socialConnection = $this->instagramConnection($tenant, $connection);

        return response()->json([
            'data' => $this->latestMedia($socialConnection),
        ]);
    }

    private function instagramConnection(Tenant $tenant, int $connection): SocialConnection
    {
        return SocialConnection::query()
            ->where('tenant_id', $tenant->id)
            ->where('platform', 'instagram')
            ->whereKey($connection)
            ->firstOrFail();
    }

    private function latestMedia(SocialConnection $connection)
    {
        return $connection->mediaItems()
            ->select([
                'id',
                'tenant_id',
                'social_connection_id',
                'platform',
                'external_id',
                'media_type',
                'caption',
                'media_url',
                'thumbnail_url',
                'permalink',
                'published_at',
            ])
            ->latest('published_at')
            ->limit(24)
            ->get();
    }

    private function ensureCanManageConnections(Request $request, Tenant $tenant): void
    {
        $membership = $request->user()
            ->tenants()
            ->whereKey($tenant->id)
            ->first();

        $role = $membership?->pivot?->role;

        abort_unless(in_array($role, ['owner', 'admin'], true), 403);
    }
}
