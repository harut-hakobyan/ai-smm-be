<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessApprovalChangeRequestJob;
use App\Models\SocialContentApprovalEvent;
use App\Models\SocialContentCalendarItem;
use App\Models\SocialContentCalendarPlan;
use App\Models\SocialVisualAsset;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Social\ManageContentApproval;
use App\Services\Social\ResolveTenantSmmCapabilities;
use App\Services\Social\ValidateTenantPublishableVisual;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

final class ApprovalQueueController extends Controller
{
    public function __construct(
        private readonly ValidateTenantPublishableVisual $visualValidator,
    ) {}

    public function index(
        Tenant $tenant,
        ResolveTenantSmmCapabilities $capabilities,
    ): JsonResponse {
        $resolved = $capabilities->resolve($tenant);
        $plan = SocialContentCalendarPlan::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'active')
            ->with([
                'items.draft.review',
                'items.visualAssets.review',
                'items.lockedDraft.review',
                'items.lockedVisualAsset.review',
                'items.approvedBy:id,name',
                'items.approvalEvents.user:id,name',
            ])
            ->latest('id')
            ->first();

        $items = $plan
            ? $plan->items->map(fn (SocialContentCalendarItem $item): array =>
                $this->itemRow($tenant, $item)
            )->values()
            : collect();

        return response()->json([
            'data' => [
                'mode' => $resolved['mode'],
                'approval_mode' => $resolved['approval_mode'],
                'human_approval_required' => $resolved['human_approval_required'],
                'automatic_approval_allowed' => $resolved['automatic_approval_allowed'],
                'shadow_mode' => in_array($resolved['mode'], ['manual', 'draft'], true),
                'publishing_allowed' => $resolved['approved_publishing_allowed'],
                'active_plan_id' => $plan?->id,
                'timezone' => $plan?->timezone ?? $tenant->timezone,
                'stats' => [
                    'total' => $items->count(),
                    'pending' => $items->where('approval_status', 'pending')->count(),
                    'ready_to_publish' => $items->where('ready_to_publish', true)->count(),
                    'changes_requested' => $items->where('approval_status', 'changes_requested')->count(),
                    'rejected' => $items->where('approval_status', 'rejected')->count(),
                ],
                'items' => $items->all(),
            ],
        ]);
    }

    public function approve(
        Request $request,
        Tenant $tenant,
        int $calendarItem,
        ManageContentApproval $approval,
    ): JsonResponse {
        $this->ensureCanManage($request, $tenant);

        $validated = $request->validate([
            'draft_id' => ['required', 'integer', 'min:1'],
            'visual_asset_id' => ['required', 'integer', 'min:1'],
            'comment' => ['nullable', 'string', 'max:2000'],
        ]);

        $item = $this->calendarItem($tenant, $calendarItem);

        try {
            $item = $approval->approve(
                $tenant,
                $item,
                $this->user($request),
                (int) $validated['draft_id'],
                (int) $validated['visual_asset_id'],
                isset($validated['comment']) ? (string) $validated['comment'] : null,
            );
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json([
            'data' => $this->freshItemRow($tenant, $item),
        ]);
    }

    public function requestChanges(
        Request $request,
        Tenant $tenant,
        int $calendarItem,
        ManageContentApproval $approval,
    ): JsonResponse {
        $this->ensureCanManage($request, $tenant);

        $validated = $request->validate([
            'comment' => ['required', 'string', 'min:3', 'max:2000'],
        ]);

        $user = $this->user($request);
        $item = $approval->requestChanges(
            $tenant,
            $this->calendarItem($tenant, $calendarItem),
            $user,
            (string) $validated['comment'],
        );

        $event = SocialContentApprovalEvent::query()
            ->where('tenant_id', $tenant->id)
            ->where('calendar_item_id', $item->id)
            ->where('user_id', $user->id)
            ->where('action', 'changes_requested')
            ->latest('id')
            ->first();

        if ($event) {
            ProcessApprovalChangeRequestJob::dispatch(
                (int) $tenant->id,
                (int) $item->id,
                (int) $event->id,
            );
        }

        return response()->json([
            'data' => $this->freshItemRow($tenant, $item),
        ]);
    }

    public function reject(
        Request $request,
        Tenant $tenant,
        int $calendarItem,
        ManageContentApproval $approval,
    ): JsonResponse {
        $this->ensureCanManage($request, $tenant);

        $validated = $request->validate([
            'comment' => ['required', 'string', 'min:3', 'max:2000'],
        ]);

        $item = $approval->reject(
            $tenant,
            $this->calendarItem($tenant, $calendarItem),
            $this->user($request),
            (string) $validated['comment'],
        );

        return response()->json([
            'data' => $this->freshItemRow($tenant, $item),
        ]);
    }

    private function freshItemRow(
        Tenant $tenant,
        SocialContentCalendarItem $item,
    ): array {
        $fresh = SocialContentCalendarItem::query()
            ->where('tenant_id', $tenant->id)
            ->whereKey($item->id)
            ->with([
                'draft.review',
                'visualAssets.review',
                'lockedDraft.review',
                'lockedVisualAsset.review',
                'approvedBy:id,name',
                'approvalEvents.user:id,name',
            ])
            ->firstOrFail();

        return $this->itemRow($tenant, $fresh);
    }

    /** @return array<string,mixed> */
    private function itemRow(
        Tenant $tenant,
        SocialContentCalendarItem $item,
    ): array {
        $draft = $item->draft;

        $approvedVisuals = $item->visualAssets
            ->filter(static fn (SocialVisualAsset $asset): bool =>
                $asset->status === 'approved'
                && $asset->social_content_draft_id === $item->social_content_draft_id
            )
            ->sortByDesc('id')
            ->values();

        $recommendedPurpose = match ($draft?->content_type) {
            'story' => 'story_image',
            'story_video' => 'story_video',
            'reel' => 'reel',
            'carousel' => 'carousel_cover',
            default => 'post_image',
        };

        $recommendedVisual = $approvedVisuals
            ->filter(static fn (SocialVisualAsset $asset): bool =>
                $asset->purpose === $recommendedPurpose
            )
            ->first(function (SocialVisualAsset $asset) use (
                $tenant,
                $item,
                $draft,
            ): bool {
                if (! $draft) {
                    return false;
                }

                try {
                    $this->visualValidator->validate(
                        $tenant,
                        $item,
                        $draft,
                        $asset,
                    );

                    return true;
                } catch (RuntimeException) {
                    return false;
                }
            });

        $approvalVisuals = $approvedVisuals->take(5);

        if ($draft?->content_type === 'carousel' && $recommendedVisual) {
            $manifestIds = collect(
                is_array($recommendedVisual->metadata)
                    ? ($recommendedVisual->metadata['carousel_asset_ids'] ?? [])
                    : [],
            )
                ->filter(static fn ($value): bool => is_numeric($value))
                ->map('intval')
                ->values()
                ->all();

            if (count($manifestIds) === 4) {
                $approvalVisuals = $approvedVisuals
                    ->filter(static fn (SocialVisualAsset $asset): bool =>
                        in_array((int) $asset->id, $manifestIds, true)
                    )
                    ->sortBy(static function (SocialVisualAsset $asset) use ($manifestIds): int {
                        $position = array_search((int) $asset->id, $manifestIds, true);

                        return $position === false ? PHP_INT_MAX : $position;
                    })
                    ->values();
            }
        }

        $revisionEvent = $item->approvalEvents->first(
            static fn ($event): bool =>
                is_array($event->snapshot)
                && is_array($event->snapshot['revision'] ?? null)
        );
        $revision = $revisionEvent
            ? ($revisionEvent->snapshot['revision'] ?? null)
            : null;

        return [
            'id' => $item->id,
            'calendar_plan_id' => $item->calendar_plan_id,
            'sequence' => $item->sequence,
            'planned_for' => $item->planned_for?->toIso8601String(),
            'planned_for_local' => $item->planned_for
                ? $item->planned_for->setTimezone($tenant->timezone)->format('Y-m-d H:i')
                : null,
            'approval_status' => $item->approval_status,
            'ready_to_publish' => $item->isReadyToPublish(),
            'approved_at' => $item->approved_at?->toIso8601String(),
            'ready_to_publish_at' => $item->ready_to_publish_at?->toIso8601String(),
            'revision' => is_array($revision)
                ? [
                    ...$revision,
                    'event_id' => $revisionEvent?->id,
                    'action' => $revisionEvent?->action,
                ]
                : null,
            'approved_by' => $item->approvedBy ? [
                'id' => $item->approvedBy->id,
                'name' => $item->approvedBy->name,
            ] : null,
            'draft' => $draft ? [
                'id' => $draft->id,
                'version' => $draft->version,
                'status' => $draft->status,
                'language' => $draft->language,
                'content_type' => $draft->content_type,
                'headline' => $draft->headline,
                'hook' => $draft->hook,
                'caption' => $draft->caption,
                'cta' => $draft->cta,
                'hashtags' => $draft->hashtags ?? [],
                'visual_brief' => $draft->visual_brief,
                'review_score' => $draft->review?->score,
            ] : null,
            'recommended_visual' => $recommendedVisual
                ? $this->visualRow($tenant, $recommendedVisual)
                : null,
            'approved_visuals' => $approvalVisuals
                ->map(fn (SocialVisualAsset $asset): array =>
                    $this->visualRow($tenant, $asset)
                )
                ->all(),
            'locked_draft' => $item->lockedDraft ? [
                'id' => $item->lockedDraft->id,
                'version' => $item->lockedDraft->version,
                'headline' => $item->lockedDraft->headline,
                'review_score' => $item->lockedDraft->review?->score,
            ] : null,
            'locked_visual' => $item->lockedVisualAsset
                ? $this->visualRow($tenant, $item->lockedVisualAsset)
                : null,
            'history' => $item->approvalEvents
                ->take(20)
                ->map(static fn ($event): array => [
                    'id' => $event->id,
                    'action' => $event->action,
                    'from_status' => $event->from_status,
                    'to_status' => $event->to_status,
                    'comment' => $event->comment,
                    'user' => $event->user ? [
                        'id' => $event->user->id,
                        'name' => $event->user->name,
                    ] : null,
                    'locked_draft_id' => $event->locked_draft_id,
                    'locked_visual_asset_id' => $event->locked_visual_asset_id,
                    'revision' => is_array($event->snapshot)
                        && is_array($event->snapshot['revision'] ?? null)
                            ? $event->snapshot['revision']
                            : null,
                    'created_at' => $event->created_at?->toIso8601String(),
                ])
                ->all(),
        ];
    }

    /** @return array<string,mixed> */
    private function visualRow(Tenant $tenant, SocialVisualAsset $asset): array
    {
        return [
            'id' => $asset->id,
            'version' => $asset->version,
            'status' => $asset->status,
            'purpose' => $asset->purpose,
            'slide_index' => is_array($asset->metadata)
                && is_numeric($asset->metadata['slide_index'] ?? null)
                    ? (int) $asset->metadata['slide_index']
                    : null,
            'width' => $asset->width,
            'height' => $asset->height,
            'review_score' => $asset->review?->score,
            'file_url' => '/api/v1/tenants/'.
                rawurlencode($tenant->getRouteKey()).
                '/visual-assets/'.$asset->id.'/file',
        ];
    }

    private function calendarItem(
        Tenant $tenant,
        int $calendarItem,
    ): SocialContentCalendarItem {
        return SocialContentCalendarItem::query()
            ->where('tenant_id', $tenant->id)
            ->whereKey($calendarItem)
            ->firstOrFail();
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

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
