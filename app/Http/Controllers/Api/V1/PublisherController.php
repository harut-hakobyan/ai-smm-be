<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Jobs\PublishInstagramPublicationJob;
use App\Models\SocialConnection;
use App\Models\SocialContentCalendarItem;
use App\Models\SocialPublication;
use App\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PublisherController extends Controller
{
    public function index(Tenant $tenant): JsonResponse
    {
        $settings = $tenant->settings()->first();
        $connection = SocialConnection::query()
            ->where('tenant_id', $tenant->id)
            ->where('platform', 'instagram')
            ->where('status', 'active')
            ->latest('id')
            ->first();

        $ready = SocialContentCalendarItem::query()
            ->where('tenant_id', $tenant->id)
            ->whereNull('calendar_archived_at')
            ->whereNull('approval_archived_at')
            ->whereNull('publisher_archived_at')
            ->where('approval_status', 'approved')
            ->whereNotNull('ready_to_publish_at')
            ->whereNotNull('locked_draft_id')
            ->whereNotNull('locked_visual_asset_id')
            ->whereHas('lockedVisualAsset', fn ($query) =>
                $query->whereNull('archived_at')
            )
            ->whereHas('plan', fn ($query) => $query->where('status', 'active'));

        $photoReady = (clone $ready)
            ->whereHas('lockedDraft', fn ($query) =>
                $query->where('status', 'approved')->where('content_type', 'photo')
            )
            ->whereHas('lockedVisualAsset', fn ($query) =>
                $query->where('status', 'approved')->where('mime_type', 'image/jpeg')
            )
            ->count();

        $storyImageReady = (clone $ready)
            ->whereHas('lockedDraft', fn ($query) =>
                $query->where('status', 'approved')->where('content_type', 'story')
            )
            ->whereHas('lockedVisualAsset', fn ($query) =>
                $query
                    ->where('status', 'approved')
                    ->where('asset_type', 'image')
                    ->where('purpose', 'story_image')
                    ->where('mime_type', 'image/jpeg')
            )
            ->with('lockedVisualAsset')
            ->get()
            ->filter(static fn (SocialContentCalendarItem $item): bool =>
                (int) ($item->lockedVisualAsset?->height ?? 0)
                    > (int) ($item->lockedVisualAsset?->width ?? 0)
            )
            ->count();

        $storyVideoReady = (clone $ready)
            ->whereHas('lockedDraft', fn ($query) =>
                $query->where('status', 'approved')->where('content_type', 'story_video')
            )
            ->whereHas('lockedVisualAsset', fn ($query) =>
                $query
                    ->where('status', 'approved')
                    ->where('asset_type', 'video')
                    ->where('purpose', 'story_video')
                    ->where('mime_type', 'video/mp4')
            )
            ->with('lockedVisualAsset')
            ->get()
            ->filter(static fn (SocialContentCalendarItem $item): bool =>
                (int) ($item->lockedVisualAsset?->height ?? 0)
                    > (int) ($item->lockedVisualAsset?->width ?? 0)
            )
            ->count();

        $storyReady = $storyImageReady + $storyVideoReady;

        $reelReady = (clone $ready)
            ->whereHas('lockedDraft', fn ($query) =>
                $query->where('status', 'approved')->where('content_type', 'reel')
            )
            ->whereHas('lockedVisualAsset', fn ($query) =>
                $query
                    ->where('status', 'approved')
                    ->where('asset_type', 'video')
                    ->where('purpose', 'reel')
                    ->where('mime_type', 'video/mp4')
            )
            ->count();

        $carouselReady = (clone $ready)
            ->whereHas('lockedDraft', fn ($query) =>
                $query
                    ->where('status', 'approved')
                    ->where('content_type', 'carousel')
            )
            ->whereHas('lockedVisualAsset', fn ($query) =>
                $query
                    ->where('status', 'approved')
                    ->where('asset_type', 'image')
                    ->where('purpose', 'carousel_cover')
                    ->where('mime_type', 'image/jpeg')
            )
            ->with('lockedVisualAsset')
            ->get()
            ->filter(static function (SocialContentCalendarItem $item): bool {
                $visual = $item->lockedVisualAsset;
                $metadata = $visual && is_array($visual->metadata)
                    ? $visual->metadata
                    : [];

                return collect($metadata['carousel_asset_ids'] ?? [])
                    ->filter(static fn ($value): bool => is_numeric($value))
                    ->unique()
                    ->count() === 4;
            })
            ->count();

        $supportedReady = $photoReady + $storyReady + $reelReady + $carouselReady;
        $unsupportedReady = max(0, (clone $ready)->count() - $supportedReady);

        $publications = SocialPublication::query()
            ->where('tenant_id', $tenant->id)
            ->whereNull('archived_at')
            ->with([
                'calendarItem:id,planned_for,status,approval_status',
                'lockedDraft:id,headline,content_type,language,version',
                'lockedVisualAsset:id,version,purpose',
            ])
            ->latest('id')
            ->limit(25)
            ->get()
            ->map(static fn (SocialPublication $publication): array => [
                'id' => $publication->id,
                'status' => $publication->status,
                'calendar_item_id' => $publication->calendar_item_id,
                'scheduled_for' => $publication->scheduled_for?->toIso8601String(),
                'attempt_count' => $publication->attempt_count,
                'next_attempt_at' => $publication->next_attempt_at?->toIso8601String(),
                'instagram_media_id' => $publication->instagram_media_id,
                'permalink' => $publication->permalink,
                'last_error' => $publication->last_error,
                'published_at' => $publication->published_at?->toIso8601String(),
                'draft' => $publication->lockedDraft ? [
                    'id' => $publication->lockedDraft->id,
                    'version' => $publication->lockedDraft->version,
                    'headline' => $publication->lockedDraft->headline,
                    'content_type' => $publication->lockedDraft->content_type,
                    'language' => $publication->lockedDraft->language,
                ] : null,
                'visual' => $publication->lockedVisualAsset ? [
                    'id' => $publication->lockedVisualAsset->id,
                    'version' => $publication->lockedVisualAsset->version,
                    'purpose' => $publication->lockedVisualAsset->purpose,
                ] : null,
            ])
            ->all();

        return response()->json([
            'data' => [
                'global_enabled' => config('social.publish_enabled') === true,
                'tenant_enabled' => $settings?->publishing_enabled === true,
                'approval_mode' => $settings?->approval_mode ?? 'approval_required',
                'instagram_connected' => $connection !== null,
                'instagram_username' => $connection?->username,
                'publish_scope_granted' => $connection
                    ? in_array(
                        'instagram_business_content_publish',
                        $connection->scopes ?? [],
                        true,
                    )
                    : false,
                'photo_ready' => $photoReady,
                'story_ready' => $storyReady,
                'story_image_ready' => $storyImageReady,
                'story_video_ready' => $storyVideoReady,
                'reel_ready' => $reelReady,
                'carousel_ready' => $carouselReady,
                'supported_ready' => $supportedReady,
                'unsupported_ready' => $unsupportedReady,
                'due_now' => (clone $ready)
                    ->where('planned_for', '<=', now())
                    ->count(),
                'publications' => $publications,
                'supported_content_types' => ['photo', 'story', 'story_video', 'reel', 'carousel'],
                'publishing_active' =>
                    config('social.publish_enabled') === true
                    && $settings?->publishing_enabled === true
                    && $connection !== null,
            ],
        ]);
    }

    public function retry(
        Request $request,
        Tenant $tenant,
        int $publication,
    ): JsonResponse {
        $this->ensureCanManage($request, $tenant);

        $row = SocialPublication::query()
            ->where('tenant_id', $tenant->id)
            ->whereKey($publication)
            ->whereNull('archived_at')
            ->firstOrFail();

        abort_unless(
            in_array(
                $row->status,
                ['failed', 'retry_scheduled', 'reconcile_required', 'reconcile_manual'],
                true,
            ),
            422,
            'Only failed or retryable publications can be retried.',
        );
        abort_if($row->instagram_media_id !== null, 422, 'Publication is already linked to Instagram media.');

        $row->loadMissing('calendarItem.plan');
        abort_unless(
            $row->calendarItem?->calendar_archived_at === null
                && $row->calendarItem?->approval_archived_at === null
                && $row->calendarItem?->publisher_archived_at === null,
            422,
            'Publication workflow item has been archived.',
        );
        abort_unless(
            $row->calendarItem?->plan?->status === 'active',
            422,
            'Publication calendar plan is no longer active.',
        );
        abort_unless(
            $row->calendarItem?->isReadyToPublish(),
            422,
            'Calendar item is no longer ready to publish.',
        );
        abort_unless(
            $row->calendarItem->locked_draft_id === $row->locked_draft_id
                && $row->calendarItem->locked_visual_asset_id === $row->locked_visual_asset_id,
            422,
            'Locked approval versions no longer match this publication.',
        );

        $reconcileOnly = in_array(
            $row->status,
            ['reconcile_required', 'reconcile_manual'],
            true,
        );

        $row->forceFill([
            'status' => $reconcileOnly ? 'reconcile_required' : 'pending',
            'instagram_container_id' => $reconcileOnly
                ? $row->instagram_container_id
                : null,
            'carousel_state' => $reconcileOnly
                ? $row->carousel_state
                : null,
            'next_attempt_at' => null,
            'failed_at' => null,
            'last_error' => null,
        ])->save();

        PublishInstagramPublicationJob::dispatch(
            (int) $row->tenant_id,
            (int) $row->id,
        );

        return response()->json(['data' => $row->refresh()]);
    }

    public function destroy(
        Request $request,
        Tenant $tenant,
        int $publication,
    ): JsonResponse {
        $this->ensureCanManage($request, $tenant);

        $row = SocialPublication::query()
            ->where('tenant_id', $tenant->id)
            ->whereKey($publication)
            ->whereNull('archived_at')
            ->firstOrFail();

        $this->archivePublication($row);

        return response()->json([
            'data' => [
                'publication_id' => $row->id,
                'mode' => 'archived',
                'published_record_preserved' => $row->status === 'published',
            ],
        ]);
    }

    public function destroyAll(
        Request $request,
        Tenant $tenant,
    ): JsonResponse {
        $this->ensureCanManage($request, $tenant);

        $rows = SocialPublication::query()
            ->where('tenant_id', $tenant->id)
            ->whereNull('archived_at')
            ->get();

        foreach ($rows as $row) {
            $this->archivePublication($row);
        }

        return response()->json([
            'data' => ['archived_publications' => $rows->count()],
        ]);
    }

    private function archivePublication(SocialPublication $publication): void
    {
        $publication->forceFill([
            'archived_at' => now(),
            'next_attempt_at' => null,
        ])->save();

        SocialContentCalendarItem::query()
            ->where('tenant_id', $publication->tenant_id)
            ->whereKey($publication->calendar_item_id)
            ->update([
                'publisher_archived_at' => now(),
                'updated_at' => now(),
            ]);
    }

    private function ensureCanManage(Request $request, Tenant $tenant): void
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
