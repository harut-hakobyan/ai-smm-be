<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\SocialContentCalendarItem;
use App\Models\SocialContentCalendarPlan;
use App\Models\Tenant;
use App\Services\Social\PlanTenantContentCalendar;
use App\Services\Social\ResolveTenantSmmCapabilities;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

final class ContentCalendarController extends Controller
{
    public function show(
        Tenant $tenant,
        ResolveTenantSmmCapabilities $capabilities,
    ): JsonResponse {
        $resolved = $capabilities->resolve($tenant);
        $active = SocialContentCalendarPlan::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'active')
            ->with(['items.draft.review'])
            ->latest('id')
            ->first();

        $history = SocialContentCalendarPlan::query()
            ->where('tenant_id', $tenant->id)
            ->latest('id')
            ->limit(5)
            ->get();

        return response()->json([
            'data' => [
                'mode' => $resolved['mode'],
                'shadow_mode' => in_array($resolved['mode'], ['manual', 'draft'], true),
                'publishing_allowed' => $resolved['approved_publishing_allowed'],
                'active_plan' => $active ? $this->planRow($active) : null,
                'recent_plans' => $history->map(fn (SocialContentCalendarPlan $plan): array => [
                    'id' => $plan->id,
                    'status' => $plan->status,
                    'confidence' => $plan->confidence,
                    'starts_on' => $plan->starts_on?->toDateString(),
                    'ends_on' => $plan->ends_on?->toDateString(),
                    'planned_items' => $plan->planned_items,
                    'planned_at' => $plan->planned_at?->toIso8601String(),
                ])->all(),
            ],
        ]);
    }

    public function plan(
        Request $request,
        Tenant $tenant,
        PlanTenantContentCalendar $planner,
        ResolveTenantSmmCapabilities $capabilities,
    ): JsonResponse {
        $this->ensureCanManage($request, $tenant);
        $resolved = $capabilities->resolve($tenant);

        abort_unless(
            ($resolved['stages']['calendar'] ?? false) === true,
            422,
            'Calendar Planner is disabled for this tenant.',
        );

        $force = filter_var($request->input('force', false), FILTER_VALIDATE_BOOL);

        try {
            $plan = $planner->plan($tenant, $force);
        } catch (RuntimeException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
            ], 422);
        }

        return response()->json([
            'data' => $this->planRow($plan),
        ]);
    }

    public function destroy(
        Request $request,
        Tenant $tenant,
        int $calendarItem,
    ): JsonResponse {
        $this->ensureCanManage($request, $tenant);

        $item = SocialContentCalendarItem::query()
            ->where('tenant_id', $tenant->id)
            ->whereKey($calendarItem)
            ->firstOrFail();

        $item->forceFill([
            'calendar_archived_at' => now(),
        ])->save();

        return response()->json([
            'data' => [
                'calendar_item_id' => $item->id,
                'mode' => 'archived',
            ],
        ]);
    }

    public function destroyAll(
        Request $request,
        Tenant $tenant,
    ): JsonResponse {
        $this->ensureCanManage($request, $tenant);

        $plan = SocialContentCalendarPlan::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'active')
            ->latest('id')
            ->first();

        if (! $plan) {
            return response()->json([
                'data' => ['archived_items' => 0],
            ]);
        }

        $count = SocialContentCalendarItem::query()
            ->where('tenant_id', $tenant->id)
            ->where('calendar_plan_id', $plan->id)
            ->whereNull('calendar_archived_at')
            ->update([
                'calendar_archived_at' => now(),
                'updated_at' => now(),
            ]);

        return response()->json([
            'data' => ['archived_items' => $count],
        ]);
    }

    /** @return array<string,mixed> */
    private function planRow(SocialContentCalendarPlan $plan): array
    {
        $plan->loadMissing(['items.draft.review']);

        $visibleItems = $plan->items
            ->whereNull('calendar_archived_at')
            ->values();

        return [
            'id' => $plan->id,
            'tenant_id' => $plan->tenant_id,
            'smm_director_run_id' => $plan->smm_director_run_id,
            'generation_run_id' => $plan->generation_run_id,
            'status' => $plan->status,
            'timezone' => $plan->timezone,
            'starts_on' => $plan->starts_on?->toDateString(),
            'ends_on' => $plan->ends_on?->toDateString(),
            'recommended_posts_per_week' => $plan->recommended_posts_per_week,
            'planned_items' => $visibleItems->count(),
            'confidence' => $plan->confidence,
            'rationale' => $plan->rationale,
            'evidence' => $plan->evidence ?? [],
            'planned_at' => $plan->planned_at?->toIso8601String(),
            'items' => $visibleItems->map(function ($item) use ($plan): array {
                $draft = $item->draft;

                return [
                    'id' => $item->id,
                    'sequence' => $item->sequence,
                    'planned_for' => $item->planned_for?->toIso8601String(),
                    'planned_for_local' => $item->planned_for
                        ? $item->planned_for
                            ->setTimezone($plan->timezone)
                            ->format('Y-m-d H:i')
                        : null,
                    'status' => $item->status,
                    'slot_source' => $item->slot_source,
                    'slot_confidence' => $item->slot_confidence,
                    'rationale' => $item->rationale,
                    'evidence' => $item->evidence ?? [],
                    'draft' => $draft ? [
                        'id' => $draft->id,
                        'draft_group_uuid' => $draft->draft_group_uuid,
                        'version' => $draft->version,
                        'status' => $draft->status,
                        'language' => $draft->language,
                        'content_type' => $draft->content_type,
                        'funnel_stage' => $draft->funnel_stage,
                        'content_pillar' => $draft->content_pillar,
                        'headline' => $draft->headline,
                        'hook' => $draft->hook,
                        'caption' => $draft->caption,
                        'visual_brief' => $draft->visual_brief,
                        'review_score' => $draft->review?->score,
                    ] : null,
                ];
            })->all(),
        ];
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
