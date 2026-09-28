<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\PaidGrowthExecutionPackage;
use App\Models\PaidGrowthMetaExecution;
use App\Models\Tenant;
use App\Services\Social\ActivatePaidGrowthMetaExecution;
use App\Services\Social\ExecuteApprovedPaidGrowthPackage;
use App\Services\Social\PausePaidGrowthMetaExecution;
use App\Services\Social\SyncPaidGrowthMetaExecution;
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
                'latestSnapshot',
                'latestActivationEvent.requestedBy:id,name',
            ])
            ->latest('id')
            ->limit(100)
            ->get();

        return response()->json([
            'data' => [
                'execution_enabled' => config(
                    'social.openai.paid_growth.execution_enabled',
                ) === true,
                'activation_enabled' => config(
                    'social.openai.paid_growth.activation_enabled',
                ) === true,
                'activation_confirmation_phrase' => ActivatePaidGrowthMetaExecution::CONFIRMATION_PHRASE,
                'activation_endpoint_available' => true,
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

    public function sync(
        Request $request,
        Tenant $tenant,
        PaidGrowthMetaExecution $execution,
        SyncPaidGrowthMetaExecution $syncer,
    ): JsonResponse {
        $this->ensureCanManage($request, $tenant);
        $this->ensureTenantExecution($tenant, $execution);

        try {
            $snapshot = $syncer->sync($tenant, $execution);

            return response()->json([
                'data' => [
                    'execution' => $this->row(
                        $execution->refresh()->load('latestSnapshot'),
                    ),
                    'snapshot' => $this->snapshotRow($snapshot),
                ],
            ]);
        } catch (RuntimeException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
            ], 422);
        }
    }

    public function pause(
        Request $request,
        Tenant $tenant,
        PaidGrowthMetaExecution $execution,
        PausePaidGrowthMetaExecution $pauser,
    ): JsonResponse {
        $this->ensureCanManage($request, $tenant);
        $this->ensureTenantExecution($tenant, $execution);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);

        try {
            $paused = $pauser->pause(
                $tenant,
                $execution,
                $validated['reason'],
            );

            return response()->json([
                'data' => $this->row(
                    $paused->load('latestSnapshot'),
                ),
            ]);
        } catch (RuntimeException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
            ], 422);
        }
    }

    public function activate(
        Request $request,
        Tenant $tenant,
        PaidGrowthMetaExecution $execution,
        ActivatePaidGrowthMetaExecution $activator,
    ): JsonResponse {
        $this->ensureCanManage($request, $tenant);
        $this->ensureTenantExecution($tenant, $execution);

        $validated = $request->validate([
            'confirmation' => ['required', 'string', 'max:64'],
            'execution_uuid' => ['required', 'string', 'max:64'],
            'daily_budget' => ['required', 'numeric', 'gt:0'],
            'currency' => ['required', 'string', 'max:8'],
        ]);

        try {
            $event = $activator->activate(
                $tenant,
                $execution,
                $request->user(),
                $validated,
            );

            return response()->json([
                'data' => [
                    'activation_event' => [
                        'id' => $event->id,
                        'uuid' => $event->uuid,
                        'status' => $event->status,
                        'remote_statuses' => $event->remote_statuses ?? [],
                        'result' => $event->result ?? [],
                        'activated_at' => $event->activated_at?->toIso8601String(),
                        'rolled_back_at' => $event->rolled_back_at?->toIso8601String(),
                        'requested_by' => $event->requestedBy ? [
                            'id' => $event->requestedBy->id,
                            'name' => $event->requestedBy->name,
                        ] : null,
                    ],
                    'execution' => $this->row(
                        $execution->refresh()->load([
                            'latestSnapshot',
                            'latestActivationEvent.requestedBy:id,name',
                        ]),
                    ),
                ],
            ]);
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
            'latest_snapshot' => $execution->latestSnapshot
                ? $this->snapshotRow($execution->latestSnapshot)
                : null,
            'latest_activation_event' => $execution->latestActivationEvent ? [
                'id' => $execution->latestActivationEvent->id,
                'uuid' => $execution->latestActivationEvent->uuid,
                'status' => $execution->latestActivationEvent->status,
                'activated_at' => $execution->latestActivationEvent->activated_at?->toIso8601String(),
                'rolled_back_at' => $execution->latestActivationEvent->rolled_back_at?->toIso8601String(),
                'error' => $execution->latestActivationEvent->error,
                'requested_by' => $execution->latestActivationEvent->requestedBy ? [
                    'id' => $execution->latestActivationEvent->requestedBy->id,
                    'name' => $execution->latestActivationEvent->requestedBy->name,
                ] : null,
            ] : null,
            'created_at' => $execution->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string,mixed> */
    private function snapshotRow($snapshot): array
    {
        return [
            'id' => $snapshot->id,
            'campaign_status' => $snapshot->campaign_status,
            'campaign_effective_status' => $snapshot->campaign_effective_status,
            'adset_status' => $snapshot->adset_status,
            'adset_effective_status' => $snapshot->adset_effective_status,
            'ad_status' => $snapshot->ad_status,
            'ad_effective_status' => $snapshot->ad_effective_status,
            'account_currency' => $snapshot->account_currency,
            'spend' => $snapshot->spend,
            'impressions' => $snapshot->impressions,
            'clicks' => $snapshot->clicks,
            'reach' => $snapshot->reach,
            'frequency' => $snapshot->frequency,
            'actions' => $snapshot->actions ?? [],
            'action_values' => $snapshot->action_values ?? [],
            'derived_metrics' => $snapshot->derived_metrics ?? [],
            'insights_error' => $snapshot->insights_error,
            'observed_at' => $snapshot->observed_at?->toIso8601String(),
        ];
    }

    private function ensureTenantExecution(
        Tenant $tenant,
        PaidGrowthMetaExecution $execution,
    ): void {
        abort_unless(
            (int) $execution->tenant_id === (int) $tenant->id,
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
