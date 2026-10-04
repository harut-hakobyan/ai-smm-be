<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\PaidGrowthAdDraft;
use App\Models\PaidGrowthPlanItem;
use App\Models\Tenant;
use App\Services\Social\BuildPaidGrowthAdDraft;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PaidGrowthAdDraftController extends Controller
{
    public function index(Tenant $tenant): JsonResponse
    {
        $drafts = PaidGrowthAdDraft::query()
            ->where('tenant_id', $tenant->id)
            ->with([
                'item:id,paid_growth_plan_id,product_name,audience_type,priority_score,confidence',
                'createdBy:id,name',
                'approvedBy:id,name',
                'rejectedBy:id,name',
            ])
            ->latest('id')
            ->limit(100)
            ->get();

        return response()->json([
            'data' => $drafts->map(
                fn (PaidGrowthAdDraft $draft): array => $this->row($draft),
            )->values()->all(),
        ]);
    }

    public function store(
        Request $request,
        Tenant $tenant,
        PaidGrowthPlanItem $planItem,
        BuildPaidGrowthAdDraft $builder,
    ): JsonResponse {
        $this->ensureCanManage($request, $tenant);
        $this->ensureTenantItem($tenant, $planItem);

        $draft = $builder->build(
            $tenant,
            $planItem,
            $request->user(),
        );

        return response()->json([
            'data' => $this->row($draft),
        ], 201);
    }

    public function approve(
        Request $request,
        Tenant $tenant,
        PaidGrowthAdDraft $draft,
    ): JsonResponse {
        $this->ensureCanManage($request, $tenant);
        $this->ensureTenantDraft($tenant, $draft);

        abort_unless(
            $draft->status === 'draft',
            422,
            'Only a draft proposal can be approved.',
        );

        abort_if(
            $draft->expires_at?->isPast() === true,
            422,
            'This ad draft expired. Generate a fresh draft from the current Paid Growth plan.',
        );

        $readiness = is_array($draft->readiness)
            ? $draft->readiness
            : [];

        $readiness['human_approval'] = true;
        $readiness['approval_locked'] = true;
        $readiness['execution_build_ready'] = $this->executionBuildReady(
            $readiness,
        );
        $readiness['real_money_execution_allowed'] = false;

        $draft->forceFill([
            'status' => 'approved',
            'approved_by_user_id' => $request->user()->id,
            'approved_at' => now(),
            'rejected_by_user_id' => null,
            'rejected_at' => null,
            'rejection_reason' => null,
            'readiness' => $readiness,
        ])->save();

        return response()->json([
            'data' => $this->row(
                $draft->refresh()->load([
                    'item',
                    'createdBy:id,name',
                    'approvedBy:id,name',
                    'rejectedBy:id,name',
                ]),
            ),
        ]);
    }

    public function reject(
        Request $request,
        Tenant $tenant,
        PaidGrowthAdDraft $draft,
    ): JsonResponse {
        $this->ensureCanManage($request, $tenant);
        $this->ensureTenantDraft($tenant, $draft);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);

        abort_unless(
            in_array($draft->status, ['draft', 'approved'], true),
            422,
            'Only a draft or approved proposal can be rejected.',
        );

        $readiness = is_array($draft->readiness)
            ? $draft->readiness
            : [];

        $readiness['human_approval'] = false;
        $readiness['approval_locked'] = true;
        $readiness['execution_build_ready'] = false;
        $readiness['real_money_execution_allowed'] = false;

        $draft->forceFill([
            'status' => 'rejected',
            'approved_by_user_id' => null,
            'approved_at' => null,
            'rejected_by_user_id' => $request->user()->id,
            'rejected_at' => now(),
            'rejection_reason' => $validated['reason'],
            'readiness' => $readiness,
        ])->save();

        return response()->json([
            'data' => $this->row(
                $draft->refresh()->load([
                    'item',
                    'createdBy:id,name',
                    'approvedBy:id,name',
                    'rejectedBy:id,name',
                ]),
            ),
        ]);
    }

    /** @return array<string,mixed> */
    private function row(PaidGrowthAdDraft $draft): array
    {
        $draft->loadMissing([
            'item',
            'createdBy:id,name',
            'approvedBy:id,name',
            'rejectedBy:id,name',
        ]);

        return [
            'id' => $draft->id,
            'uuid' => $draft->uuid,
            'status' => $draft->status,
            'version' => $draft->version,
            'plan_id' => $draft->paid_growth_plan_id,
            'plan_item_id' => $draft->paid_growth_plan_item_id,
            'product_name' => $draft->item?->product_name
                ?? ($draft->commercial_snapshot['product_name'] ?? null),
            'audience_type' => $draft->item?->audience_type
                ?? ($draft->targeting_snapshot['audience_type'] ?? null),
            'objective_intent' => $draft->objective_intent,
            'destination' => $draft->destination,
            'currency' => $draft->currency,
            'daily_budget' => $draft->daily_budget,
            'selected_ad_account_id' => $draft->selected_ad_account_id,
            'commercial_snapshot' => $draft->commercial_snapshot ?? [],
            'targeting_snapshot' => $draft->targeting_snapshot ?? [],
            'creative_snapshot' => $draft->creative_snapshot ?? [],
            'meta_payload_preview' => $draft->meta_payload_preview ?? [],
            'readiness' => $draft->readiness ?? [],
            'safety_constraints' => $draft->safety_constraints ?? [],
            'created_by' => $draft->createdBy ? [
                'id' => $draft->createdBy->id,
                'name' => $draft->createdBy->name,
            ] : null,
            'approved_by' => $draft->approvedBy ? [
                'id' => $draft->approvedBy->id,
                'name' => $draft->approvedBy->name,
            ] : null,
            'approved_at' => $draft->approved_at?->toIso8601String(),
            'rejected_by' => $draft->rejectedBy ? [
                'id' => $draft->rejectedBy->id,
                'name' => $draft->rejectedBy->name,
            ] : null,
            'rejected_at' => $draft->rejected_at?->toIso8601String(),
            'rejection_reason' => $draft->rejection_reason,
            'expires_at' => $draft->expires_at?->toIso8601String(),
            'created_at' => $draft->created_at?->toIso8601String(),
        ];
    }

    private function executionBuildReady(array $readiness): bool
    {
        foreach ([
            'meta_account_verified',
            'verified_product',
            'real_tenant_media',
            'budget_guardrail_ready',
            'commercial_audience_only',
            'audience_capability_ready',
            'creative_actor_ready',
            'destination_capability_ready',
            'ad_director_allows_ad_draft',
            'human_approval',
        ] as $key) {
            if (($readiness[$key] ?? false) !== true) {
                return false;
            }
        }

        return true;
    }

    private function ensureTenantItem(
        Tenant $tenant,
        PaidGrowthPlanItem $item,
    ): void {
        abort_unless(
            (int) $item->tenant_id === (int) $tenant->id,
            404,
        );
    }

    private function ensureTenantDraft(
        Tenant $tenant,
        PaidGrowthAdDraft $draft,
    ): void {
        abort_unless(
            (int) $draft->tenant_id === (int) $tenant->id,
            404,
        );
    }

    private function ensureCanManage(
        Request $request,
        Tenant $tenant,
    ): void {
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
