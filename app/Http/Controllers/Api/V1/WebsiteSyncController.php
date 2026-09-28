<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Jobs\SyncTenantWebsiteJob;
use App\Models\SocialSourceAsset;
use App\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class WebsiteSyncController extends Controller
{
    public function show(Tenant $tenant): JsonResponse
    {
        $profile = $tenant->businessProfile()->first();
        $settings = $tenant->settings()->firstOrCreate(
            ['tenant_id' => $tenant->id],
            [],
        );

        $media = SocialSourceAsset::query()
            ->where('tenant_id', $tenant->id)
            ->where('source_type', 'website')
            ->where('status', 'active');

        $knowledge = $tenant->businessKnowledgeItems()
            ->where('source_type', 'website');

        return response()->json([
            'data' => [
                'website' => $profile?->website,
                'configured' => filled($profile?->website),
                'auto_sync' => (bool) $settings->website_auto_sync,
                'sync_interval_hours' => (int) $settings->website_sync_interval_hours,
                'last_attempted_at' => $settings->website_last_attempted_at?->toIso8601String(),
                'last_synced_at' => $settings->website_last_synced_at?->toIso8601String(),
                'last_status' => $settings->website_last_sync_status,
                'last_error' => $settings->website_last_sync_error,
                'media_count' => (clone $media)->count(),
                'image_count' => (clone $media)->where('asset_type', 'image')->count(),
                'video_count' => (clone $media)->where('asset_type', 'video')->count(),
                'knowledge_candidate_count' => (clone $knowledge)->whereNull('verified_at')->count(),
                'verified_knowledge_count' => (clone $knowledge)->whereNotNull('verified_at')->count(),
                'latest_result' => cache()->get('tenant:'.$tenant->id.':website-sync-result'),
            ],
        ]);
    }

    public function sync(Request $request, Tenant $tenant): JsonResponse
    {
        $this->authorizeWrite($request, $tenant);

        $profile = $tenant->businessProfile()->first();
        abort_unless(filled($profile?->website), 422, 'Add a website URL to the Business Profile first.');

        $settings = $tenant->settings()->firstOrCreate(
            ['tenant_id' => $tenant->id],
            [],
        );

        if (in_array($settings->website_last_sync_status, ['queued', 'running'], true)) {
            return response()->json([
                'message' => 'Website sync is already running.',
                'data' => ['status' => $settings->website_last_sync_status],
            ], 202);
        }

        $settings->forceFill([
            'website_last_attempted_at' => now(),
            'website_last_sync_status' => 'queued',
            'website_last_sync_error' => null,
        ])->save();

        SyncTenantWebsiteJob::dispatch(
            (int) $tenant->id,
            $request->user()?->id ? (int) $request->user()->id : null,
        );

        return response()->json([
            'data' => [
                'status' => 'queued',
                'website' => $profile->website,
            ],
        ], 202);
    }

    private function authorizeWrite(Request $request, Tenant $tenant): void
    {
        $membership = $request->user()
            ->tenants()
            ->whereKey($tenant->id)
            ->first();

        abort_unless(
            in_array($membership?->pivot?->role, ['owner', 'admin'], true),
            403,
        );
    }
}
