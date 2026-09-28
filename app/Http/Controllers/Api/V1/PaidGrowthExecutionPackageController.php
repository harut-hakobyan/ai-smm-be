<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\PaidGrowthAdDraft;
use App\Models\PaidGrowthExecutionPackage;
use App\Models\Tenant;
use App\Services\Social\BuildPaidGrowthExecutionPackage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PaidGrowthExecutionPackageController extends Controller
{
    public function index(Tenant $tenant): JsonResponse
    {
        $packages = PaidGrowthExecutionPackage::query()
            ->where('tenant_id', $tenant->id)
            ->with([
                'draft:id,uuid,paid_growth_plan_item_id,status,version,objective_intent,destination',
                'createdBy:id,name',
                'approvedBy:id,name',
                'rejectedBy:id,name',
            ])
            ->latest('id')
            ->limit(100)
            ->get();

        return response()->json([
            'data' => $packages->map(
                fn (PaidGrowthExecutionPackage $package): array =>
                    $this->row($package),
            )->values()->all(),
        ]);
    }

    public function store(
        Request $request,
        Tenant $tenant,
        PaidGrowthAdDraft $draft,
        BuildPaidGrowthExecutionPackage $builder,
    ): JsonResponse {
        $this->ensureCanManage($request, $tenant);
        $this->ensureTenantDraft($tenant, $draft);

        $package = $builder->build(
            $tenant,
            $draft,
            $request->user(),
        );

        return response()->json([
            'data' => $this->row($package),
        ], 201);
    }

    public function approve(
        Request $request,
        Tenant $tenant,
        PaidGrowthExecutionPackage $package,
    ): JsonResponse {
        $this->ensureCanManage($request, $tenant);
        $this->ensureTenantPackage($tenant, $package);

        abort_unless(
            $package->status === 'draft',
            422,
            'Only a draft execution package can be approved.',
        );

        abort_if(
            $package->expires_at?->isPast() === true,
            422,
            'This execution package expired. Build a fresh package from the approved strategy draft.',
        );

        $this->assertPausedPayloads($package);

        $readiness = is_array($package->readiness)
            ? $package->readiness
            : [];
        $readiness['execution_package_approved'] = true;
        $readiness['paused_object_creation_ready'] = false;
        $readiness['activation_allowed'] = false;
        $readiness['real_money_execution_allowed'] = false;

        $package->forceFill([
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
                $package->refresh()->load([
                    'draft',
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
        PaidGrowthExecutionPackage $package,
    ): JsonResponse {
        $this->ensureCanManage($request, $tenant);
        $this->ensureTenantPackage($tenant, $package);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);

        abort_unless(
            in_array($package->status, ['draft', 'approved'], true),
            422,
            'Only a draft or approved execution package can be rejected.',
        );

        $readiness = is_array($package->readiness)
            ? $package->readiness
            : [];
        $readiness['execution_package_approved'] = false;
        $readiness['paused_object_creation_ready'] = false;
        $readiness['activation_allowed'] = false;
        $readiness['real_money_execution_allowed'] = false;

        $package->forceFill([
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
                $package->refresh()->load([
                    'draft',
                    'createdBy:id,name',
                    'approvedBy:id,name',
                    'rejectedBy:id,name',
                ]),
            ),
        ]);
    }

    /** @return array<string,mixed> */
    private function row(PaidGrowthExecutionPackage $package): array
    {
        $package->loadMissing([
            'draft',
            'createdBy:id,name',
            'approvedBy:id,name',
            'rejectedBy:id,name',
        ]);

        return [
            'id' => $package->id,
            'uuid' => $package->uuid,
            'status' => $package->status,
            'version' => $package->version,
            'draft_id' => $package->paid_growth_ad_draft_id,
            'draft_uuid' => $package->draft?->uuid,
            'graph_version' => $package->graph_version,
            'ad_account_id' => $package->ad_account_id,
            'page_id' => $package->page_id,
            'instagram_actor_id' => $package->instagram_actor_id,
            'pixel_id' => $package->pixel_id,
            'currency' => $package->currency,
            'daily_budget_major' => $package->daily_budget_major,
            'daily_budget_minor' => $package->daily_budget_minor,
            'copy_snapshot' => $package->copy_snapshot ?? [],
            'campaign_payload' => $package->campaign_payload ?? [],
            'adset_payload' => $package->adset_payload ?? [],
            'creative_payload' => $package->creative_payload ?? [],
            'ad_payload' => $package->ad_payload ?? [],
            'readiness' => $package->readiness ?? [],
            'safety_constraints' => $package->safety_constraints ?? [],
            'created_by' => $package->createdBy ? [
                'id' => $package->createdBy->id,
                'name' => $package->createdBy->name,
            ] : null,
            'approved_by' => $package->approvedBy ? [
                'id' => $package->approvedBy->id,
                'name' => $package->approvedBy->name,
            ] : null,
            'approved_at' => $package->approved_at?->toIso8601String(),
            'rejected_by' => $package->rejectedBy ? [
                'id' => $package->rejectedBy->id,
                'name' => $package->rejectedBy->name,
            ] : null,
            'rejected_at' => $package->rejected_at?->toIso8601String(),
            'rejection_reason' => $package->rejection_reason,
            'expires_at' => $package->expires_at?->toIso8601String(),
            'created_at' => $package->created_at?->toIso8601String(),
        ];
    }

    private function assertPausedPayloads(
        PaidGrowthExecutionPackage $package,
    ): void {
        $campaign = $package->campaign_payload ?? [];
        $adset = $package->adset_payload ?? [];
        $ad = $package->ad_payload ?? [];

        abort_unless(
            ($campaign['status'] ?? null) === 'PAUSED'
                && ($adset['status'] ?? null) === 'PAUSED'
                && ($ad['status'] ?? null) === 'PAUSED',
            422,
            'Execution package is invalid because every future Meta object must start PAUSED.',
        );

        abort_unless(
            ($package->safety_constraints['meta_write_allowed'] ?? true) === false
                && ($package->safety_constraints['activation_allowed'] ?? true) === false
                && ($package->safety_constraints['real_money_execution_allowed'] ?? true) === false,
            422,
            'Execution package safety lock is invalid.',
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

    private function ensureTenantPackage(
        Tenant $tenant,
        PaidGrowthExecutionPackage $package,
    ): void {
        abort_unless(
            (int) $package->tenant_id === (int) $tenant->id,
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
