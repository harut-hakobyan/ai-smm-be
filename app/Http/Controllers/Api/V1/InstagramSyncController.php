<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\SocialConnection;
use App\Models\SocialMediaInsightSnapshot;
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
                'synced_insights' => $result['synced_insights'],
                'insight_warnings' => $result['insight_warnings'],
                'media' => $this->latestMedia($socialConnection),
                'performance' => $this->performanceSummary($socialConnection),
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

    public function performance(Tenant $tenant, int $connection): JsonResponse
    {
        $socialConnection = $this->instagramConnection($tenant, $connection);

        return response()->json([
            'data' => $this->performanceSummary($socialConnection),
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
            ->with('latestInsight')
            ->select([
                'id',
                'tenant_id',
                'social_connection_id',
                'platform',
                'external_id',
                'media_type',
                'media_product_type',
                'caption',
                'media_url',
                'thumbnail_url',
                'permalink',
                'published_at',
                'like_count',
                'comments_count',
            ])
            ->latest('published_at')
            ->limit(24)
            ->get();
    }

    /**
     * @return array<string,mixed>
     */
    private function performanceSummary(SocialConnection $connection): array
    {
        $latestSnapshotIds = SocialMediaInsightSnapshot::query()
            ->where('social_connection_id', $connection->id)
            ->selectRaw('MAX(id)')
            ->groupBy('social_media_item_id');

        $snapshots = SocialMediaInsightSnapshot::query()
            ->whereIn('id', $latestSnapshotIds)
            ->with([
                'mediaItem:id,external_id,media_type,media_product_type,caption,permalink,published_at',
            ])
            ->get();

        $views = (int) $snapshots->sum(fn ($snapshot) => (int) ($snapshot->views ?? 0));
        $reach = (int) $snapshots->sum(fn ($snapshot) => (int) ($snapshot->reach ?? 0));
        $interactions = (int) $snapshots->sum(
            fn ($snapshot) => (int) ($snapshot->total_interactions ?? 0),
        );

        $top = $snapshots
            ->sortByDesc(fn ($snapshot) => (int) ($snapshot->total_interactions ?? 0))
            ->first();

        return [
            'media_with_insights' => $snapshots->count(),
            'cumulative_views' => $views,
            'cumulative_post_reach' => $reach,
            'total_interactions' => $interactions,
            'interaction_rate_on_reach' => $reach > 0
                ? round(($interactions / $reach) * 100, 2)
                : null,
            'top_media' => $top ? [
                'external_id' => $top->mediaItem?->external_id,
                'media_type' => $top->mediaItem?->media_type,
                'media_product_type' => $top->mediaItem?->media_product_type,
                'caption' => $top->mediaItem?->caption,
                'permalink' => $top->mediaItem?->permalink,
                'published_at' => $top->mediaItem?->published_at,
                'views' => $top->views,
                'reach' => $top->reach,
                'total_interactions' => $top->total_interactions,
            ] : null,
        ];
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
