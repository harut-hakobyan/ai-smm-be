<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialContentApprovalEvent;
use App\Models\SocialContentCalendarItem;
use App\Models\SocialContentDraft;
use App\Models\SocialVisualAsset;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class ManageContentApproval
{
    public function __construct(
        private readonly ValidateTenantPublishableVisual $visualValidator,
    ) {}

    public function approve(
        Tenant $tenant,
        SocialContentCalendarItem $calendarItem,
        User $user,
        int $draftId,
        int $visualAssetId,
        ?string $comment = null,
    ): SocialContentCalendarItem {
        return DB::transaction(function () use (
            $tenant,
            $calendarItem,
            $user,
            $draftId,
            $visualAssetId,
            $comment,
        ): SocialContentCalendarItem {
            $item = SocialContentCalendarItem::query()
                ->where('tenant_id', $tenant->id)
                ->whereKey($calendarItem->id)
                ->lockForUpdate()
                ->firstOrFail();

            $item->loadMissing('plan');

            if ($item->status === 'published') {
                throw new RuntimeException('Published calendar items cannot be re-approved.');
            }

            if ($item->plan?->status !== 'active') {
                throw new RuntimeException('Only items on the active calendar plan can be approved.');
            }

            $draft = SocialContentDraft::query()
                ->where('tenant_id', $tenant->id)
                ->whereKey($draftId)
                ->where('status', 'approved')
                ->first();

            if (! $draft) {
                throw new RuntimeException('The selected text draft is not Critic-approved.');
            }

            if ($draft->id !== $item->social_content_draft_id) {
                throw new RuntimeException(
                    'The selected text draft is not the exact draft assigned to this calendar item.',
                );
            }

            $visual = SocialVisualAsset::query()
                ->where('tenant_id', $tenant->id)
                ->whereKey($visualAssetId)
                ->where('calendar_item_id', $item->id)
                ->where('social_content_draft_id', $draft->id)
                ->where('status', 'approved')
                ->first();

            if (! $visual) {
                throw new RuntimeException(
                    'The selected visual is not an approved asset for this exact calendar draft.',
                );
            }

            $this->assertRepresentativeVisual(
                $tenant,
                $item,
                $draft,
                $visual,
            );

            $fromStatus = $item->approval_status;

            $item->forceFill([
                'approval_status' => 'approved',
                'locked_draft_id' => $draft->id,
                'locked_visual_asset_id' => $visual->id,
                'approved_by_user_id' => $user->id,
                'approved_at' => now(),
                'ready_to_publish_at' => now(),
            ])->save();

            $this->event(
                $tenant,
                $item,
                $user,
                'approved',
                $fromStatus,
                'approved',
                $draft,
                $visual,
                $comment,
                $visualBundle,
            );

            return $item->refresh();
        });
    }

    public function approveAutomatically(
        Tenant $tenant,
        SocialContentCalendarItem $calendarItem,
        int $draftId,
        int $visualAssetId,
        ?string $comment = null,
    ): SocialContentCalendarItem {
        return DB::transaction(function () use (
            $tenant,
            $calendarItem,
            $draftId,
            $visualAssetId,
            $comment,
        ): SocialContentCalendarItem {
            $settings = $tenant->settings()->first();

            if (! $settings
                || $settings->autopilot_enabled !== true
                || $settings->approval_mode !== 'auto_publish') {
                throw new RuntimeException(
                    'Automatic approval is not enabled for this tenant.',
                );
            }

            $item = SocialContentCalendarItem::query()
                ->where('tenant_id', $tenant->id)
                ->whereKey($calendarItem->id)
                ->lockForUpdate()
                ->firstOrFail();

            $item->loadMissing('plan');

            if ($item->status === 'published') {
                throw new RuntimeException(
                    'Published calendar items cannot be auto-approved.',
                );
            }

            if ($item->plan?->status !== 'active') {
                throw new RuntimeException(
                    'Only items on the active calendar plan can be auto-approved.',
                );
            }

            $draft = SocialContentDraft::query()
                ->where('tenant_id', $tenant->id)
                ->whereKey($draftId)
                ->where('status', 'approved')
                ->first();

            if (! $draft || $draft->id !== $item->social_content_draft_id) {
                throw new RuntimeException(
                    'The exact calendar draft is not Critic-approved.',
                );
            }

            $visual = SocialVisualAsset::query()
                ->where('tenant_id', $tenant->id)
                ->whereKey($visualAssetId)
                ->where('calendar_item_id', $item->id)
                ->where('social_content_draft_id', $draft->id)
                ->where('status', 'approved')
                ->first();

            if (! $visual) {
                throw new RuntimeException(
                    'No approved visual exists for this exact calendar draft.',
                );
            }

            $this->assertRepresentativeVisual(
                $tenant,
                $item,
                $draft,
                $visual,
            );

            $fromStatus = $item->approval_status;

            $item->forceFill([
                'approval_status' => 'approved',
                'locked_draft_id' => $draft->id,
                'locked_visual_asset_id' => $visual->id,
                'approved_by_user_id' => null,
                'approved_at' => now(),
                'ready_to_publish_at' => now(),
            ])->save();

            SocialContentApprovalEvent::query()->create([
                'tenant_id' => $tenant->id,
                'calendar_item_id' => $item->id,
                'user_id' => null,
                'action' => 'auto_approved',
                'from_status' => $fromStatus,
                'to_status' => 'approved',
                'locked_draft_id' => $draft->id,
                'locked_visual_asset_id' => $visual->id,
                'comment' => is_string($comment) && trim($comment) !== ''
                    ? mb_substr(trim($comment), 0, 2000)
                    : 'Approved automatically by tenant Autopilot policy.',
                'snapshot' => [
                    'calendar_plan_id' => $item->calendar_plan_id,
                    'planned_for' => $item->planned_for?->toIso8601String(),
                    'draft' => [
                        'id' => $draft->id,
                        'version' => $draft->version,
                        'status' => $draft->status,
                        'headline' => $draft->headline,
                        'language' => $draft->language,
                        'content_type' => $draft->content_type,
                        'review_score' => $draft->review()->value('score'),
                    ],
                    'visual' => [
                        'id' => $visual->id,
                        'version' => $visual->version,
                        'status' => $visual->status,
                        'purpose' => $visual->purpose,
                        'review_score' => $visual->review()->value('score'),
                    ],
                    'visual_bundle' => $visualBundle,
                    'human_approval' => false,
                    'approval_mode' => 'auto_publish',
                    'autopilot' => true,
                ],
            ]);

            return $item->refresh();
        });
    }

    public function requestChanges(
        Tenant $tenant,
        SocialContentCalendarItem $calendarItem,
        User $user,
        string $comment,
    ): SocialContentCalendarItem {
        return $this->transition(
            $tenant,
            $calendarItem,
            $user,
            'changes_requested',
            'changes_requested',
            $comment,
        );
    }

    public function reject(
        Tenant $tenant,
        SocialContentCalendarItem $calendarItem,
        User $user,
        string $comment,
    ): SocialContentCalendarItem {
        return $this->transition(
            $tenant,
            $calendarItem,
            $user,
            'rejected',
            'rejected',
            $comment,
        );
    }

    private function transition(
        Tenant $tenant,
        SocialContentCalendarItem $calendarItem,
        User $user,
        string $action,
        string $toStatus,
        string $comment,
    ): SocialContentCalendarItem {
        return DB::transaction(function () use (
            $tenant,
            $calendarItem,
            $user,
            $action,
            $toStatus,
            $comment,
        ): SocialContentCalendarItem {
            $item = SocialContentCalendarItem::query()
                ->where('tenant_id', $tenant->id)
                ->whereKey($calendarItem->id)
                ->lockForUpdate()
                ->firstOrFail();

            $item->loadMissing(['plan', 'draft', 'lockedDraft', 'lockedVisualAsset']);

            if ($item->status === 'published') {
                throw new RuntimeException('Published calendar items cannot change approval state.');
            }

            if ($item->plan?->status !== 'active') {
                throw new RuntimeException(
                    'Only items on the active calendar plan can change approval state.',
                );
            }

            $fromStatus = $item->approval_status;

            $item->forceFill([
                'approval_status' => $toStatus,
                'locked_draft_id' => null,
                'locked_visual_asset_id' => null,
                'approved_by_user_id' => null,
                'approved_at' => null,
                'ready_to_publish_at' => null,
            ])->save();

            $this->event(
                $tenant,
                $item,
                $user,
                $action,
                $fromStatus,
                $toStatus,
                $item->draft,
                null,
                $comment,
            );

            return $item->refresh();
        });
    }

    private function assertRepresentativeVisual(
        Tenant $tenant,
        SocialContentCalendarItem $item,
        SocialContentDraft $draft,
        SocialVisualAsset $visual,
    ): void {
        $expectedPurpose = match ($draft->content_type) {
            'reel' => 'reel',
            'carousel' => 'carousel_cover',
            default => 'post_image',
        };

        if ($visual->purpose !== $expectedPurpose) {
            throw new RuntimeException(
                'The selected visual is not the representative asset for this content type.',
            );
        }

        if ($draft->content_type !== 'carousel') {
            return;
        }

        $metadata = is_array($visual->metadata)
            ? $visual->metadata
            : [];

        $setUuid = $metadata['carousel_set_uuid'] ?? null;
        $assetIds = collect($metadata['carousel_asset_ids'] ?? [])
            ->filter('is_numeric')
            ->map('intval')
            ->unique()
            ->values();

        if (! is_string($setUuid)
            || $setUuid === ''
            || $assetIds->count() !== 4
            || $assetIds->first() !== (int) $visual->id) {
            throw new RuntimeException(
                'The selected carousel cover has an invalid slide manifest.',
            );
        }

        $assets = SocialVisualAsset::query()
            ->where('tenant_id', $tenant->id)
            ->where('calendar_item_id', $item->id)
            ->where('social_content_draft_id', $draft->id)
            ->whereIn('id', $assetIds->all())
            ->where('status', 'approved')
            ->where('asset_type', 'image')
            ->where('mime_type', 'image/jpeg')
            ->get()
            ->filter(static function (
                SocialVisualAsset $asset,
            ) use ($setUuid): bool {
                $metadata = is_array($asset->metadata)
                    ? $asset->metadata
                    : [];

                return ($metadata['carousel_set_uuid'] ?? null)
                    === $setUuid;
            })
            ->sortBy(static function (
                SocialVisualAsset $asset,
            ): int {
                $metadata = is_array($asset->metadata)
                    ? $asset->metadata
                    : [];

                return (int) ($metadata['slide_index'] ?? 0);
            })
            ->values();

        if ($assets->count() !== 4
            || $assets
                ->map(static function (
                    SocialVisualAsset $asset,
                ): int {
                    $metadata = is_array($asset->metadata)
                        ? $asset->metadata
                        : [];

                    return (int) ($metadata['slide_index'] ?? 0);
                })
                ->all() !== [1, 2, 3, 4]
            || $assets->pluck('id')->map('intval')->all()
                !== $assetIds->all()) {
            throw new RuntimeException(
                'The selected carousel cover does not reference four approved ordered slides.',
            );
        }
    }

    private function event(
        Tenant $tenant,
        SocialContentCalendarItem $item,
        User $user,
        string $action,
        ?string $fromStatus,
        string $toStatus,
        ?SocialContentDraft $draft,
        ?SocialVisualAsset $visual,
        ?string $comment,
        array $visualBundle = [],
    ): SocialContentApprovalEvent {
        return SocialContentApprovalEvent::query()->create([
            'tenant_id' => $tenant->id,
            'calendar_item_id' => $item->id,
            'user_id' => $user->id,
            'action' => $action,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'locked_draft_id' => $toStatus === 'approved' ? $draft?->id : null,
            'locked_visual_asset_id' => $toStatus === 'approved' ? $visual?->id : null,
            'comment' => is_string($comment) && trim($comment) !== ''
                ? mb_substr(trim($comment), 0, 2000)
                : null,
            'snapshot' => [
                'calendar_plan_id' => $item->calendar_plan_id,
                'planned_for' => $item->planned_for?->toIso8601String(),
                'draft' => $draft ? [
                    'id' => $draft->id,
                    'version' => $draft->version,
                    'status' => $draft->status,
                    'headline' => $draft->headline,
                    'language' => $draft->language,
                    'content_type' => $draft->content_type,
                    'review_score' => $draft->review()->value('score'),
                ] : null,
                'visual' => $visual ? [
                    'id' => $visual->id,
                    'version' => $visual->version,
                    'status' => $visual->status,
                    'purpose' => $visual->purpose,
                    'review_score' => $visual->review()->value('score'),
                ] : null,
                'visual_bundle' => $visualBundle,
                'publishing_allowed' => false,
                'human_approval' => true,
            ],
        ]);
    }
}
