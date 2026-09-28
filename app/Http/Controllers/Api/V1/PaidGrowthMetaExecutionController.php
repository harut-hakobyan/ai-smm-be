<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\PaidGrowthExecutionPackage;
use App\Models\PaidGrowthMetaExecution;
use App\Models\Tenant;
use App\Services\Social\ExecuteApprovedPaidGrowthPackage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

final class PaidGrowthMetaExecutionController extends Controller
{
    public function index(Tenant $tenant): JsonResponse
    {
        $executions = PaidGrowthMetaExecution::query()
            ->where('tenant_id', $tenant->id)
            ->with([
                'package:id,uuid,status,version,paid_growth_ad_draft_id,currency,daily_budget_major',
                'sourceAsset:id,uuid,title,asset_type,original_name',
                'createdBy:id,name',
            ])
            ->latest('id')
            ->limit(100)
            ->get();

        return response()->json([
            'data' => [
                'execution_enabled' => config(
                    'social.openai.paid_growth.execution_enabled',
                ) === true,
                'activation_endpoint_available' => false,
                'executions' => $executions->map(
                    fn (PaidGrowthMetaExecution $execution): array =>
                        $this->row($execution),
                )->values()->all(),
            ],
        ]);
    }

    public function createPaused(
        Request $request,
        Tenant $tenant,
        PaidGrowthExecutionPackage $package,
        ExecuteApprovedPaidGrowthPackage $executor,
    ): JsonResponse {
        $this->ensureCanManage($request, $tenant);
        $this->ensureTenantPackage($tenant, $package);

        try {
            $execution = $executor->execute(
                $tenant,
                $package,
                $request->user(),
            );

            return response()->json([
                'data' => $this->row($execution),
            ], $execution->wasRecentlyCreated ? 201 : 200);
        } catch (RuntimeException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
            ], 422);
        }
    }

    /** @return array<string,mixed> */
    private function row(PaidGrowthMetaExecution $execution): array
    {
        $execution->loadMissing([
            'package',
            'sourceAsset:id,uuid,title,asset_type,original_name',
            'createdBy:id,name',
        ]);

        return [
            'id' => $execution->id,
            'uuid' => $execution->uuid,
            'status' => $execution->status,
            'package_id' => $execution->paid_growth_execution_package_id,
            'package_uuid' => $execution->package?->uuid,
            'graph_version' => $execution->graph_version,
            'ad_account_id' => $execution->ad_account_id,
            'source_asset' => $execution->sourceAsset ? [
                'id' => $execution->sourceAsset->id,
                'uuid' => $execution->sourceAsset->uuid,
                'title' => $execution->sourceAsset->title,
                'asset_type' => $execution->sourceAsset->asset_type,
                'original_name' => $execution->sourceAsset->original_name,
            ] : null,
            'image_hash' => $execution->image_hash,
            'campaign_id' => $execution->campaign_id,
            'adset_id' => $execution->adset_id,
            'creative_id' => $execution->creative_id,
            'ad_id' => $execution->ad_id,
            'remote_statuses' => $execution->remote_statuses ?? [],
            'result' => $execution->result ?? [],
            'error' => $execution->error,
            'activation_allowed' => false,
            'real_money_execution_allowed' => false,
            'created_by' => $execution->createdBy ? [
                'id' => $execution->createdBy->id,
                'name' => $execution->createdBy->name,
            ] : null,
            'started_at' => $execution->started_at?->toIso8601String(),
            'completed_at' => $execution->completed_at?->toIso8601String(),
            'created_at' => $execution->created_at?->toIso8601String(),
        ];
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
