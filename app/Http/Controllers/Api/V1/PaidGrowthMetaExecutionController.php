<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Jobs\ExecutePaidGrowthMetaPausedJob;
use App\Models\PaidGrowthExecutionPackage;
use App\Models\PaidGrowthMetaExecution;
use App\Models\Tenant;
use App\Services\Social\ActivatePaidGrowthMetaExecution;
use App\Services\Social\CapturePaidGrowthMetaPerformance;
use App\Services\Social\ExecutePaidGrowthMetaPaused;
use App\Services\Social\MonitorPaidGrowthMetaPausedExecution;
use App\Services\Social\PausePaidGrowthMetaExecution;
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
                'package:id,uuid,paid_growth_ad_draft_id,status,version,approved_at',
                'createdBy:id,name',
                'latestPerformanceSnapshot',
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
                'paused_write_enabled' => config(
                    'social.openai.paid_growth.paused_write_enabled',
                ) === true,
                'paused_safety_monitor_enabled' => config(
                    'social.openai.paid_growth.paused_safety_monitor_enabled',
                    true,
                ) === true,
                'activation_enabled' => config(
                    'social.openai.paid_growth.activation_enabled',
                    false,
                ) === true,
                'activation_allowed' => config(
                    'social.openai.paid_growth.activation_enabled',
                    false,
                ) === true,
                'automatic_activation_allowed' => false,
                'real_money_activation_allowed' => config(
                    'social.openai.paid_growth.activation_enabled',
                    false,
                ) === true,
                'executions' => $executions->map(
                    fn (PaidGrowthMetaExecution $execution): array =>
                        $this->row($execution),
                )->values()->all(),
            ],
        ]);
    }

    public function store(
        Request $request,
        Tenant $tenant,
        PaidGrowthExecutionPackage $package,
        ExecutePaidGrowthMetaPaused $executor,
    ): JsonResponse {
        $this->ensureCanManage($request, $tenant);
        $this->ensureTenantPackage($tenant, $package);

        abort_unless(
            config('social.openai.paid_growth.execution_enabled') === true
                && config(
                    'social.openai.paid_growth.paused_write_enabled',
                ) === true,
            422,
            'Meta PAUSED execution is disabled by server safety switches.',
        );

        abort_unless(
            $package->status === 'approved'
                && $package->approved_at !== null
                && ($package->readiness['execution_package_approved'] ?? false) === true,
            422,
            'Approve the final execution package before creating PAUSED Meta objects.',
        );

        abort_if(
            $package->expires_at?->isPast() === true,
            422,
            'This execution package expired. Build and approve a fresh version first.',
        );

        $alreadyExecuted = PaidGrowthMetaExecution::query()
            ->where('tenant_id', $tenant->id)
            ->where('paid_growth_execution_package_id', $package->id)
            ->whereIn('status', [
                'completed',
                'active',
                'paused',
                'safety_violation',
                'remote_deleted',
                'remote_delete_failed',
            ])
            ->latest('id')
            ->first();

        abort_if(
            $alreadyExecuted !== null,
            409,
            'This immutable execution package already created PAUSED Meta objects. Build and approve a new package version before another remote creation.',
        );

        $running = PaidGrowthMetaExecution::query()
            ->where('tenant_id', $tenant->id)
            ->where('paid_growth_execution_package_id', $package->id)
            ->whereIn('status', ['queued', 'running'])
            ->latest('id')
            ->first();

        if ($running) {
            return response()->json([
                'data' => $this->row($running),
            ], 202);
        }

        $execution = PaidGrowthMetaExecution::query()->create([
            'tenant_id' => $tenant->id,
            'paid_growth_execution_package_id' => $package->id,
            'created_by_user_id' => $request->user()->id,
            'status' => 'queued',
            'mode' => 'paused_create',
            'graph_version' => $package->graph_version,
            'ad_account_id' => $package->ad_account_id,
            'package_snapshot_hash' => $executor->snapshotHash($package),
            'safety_snapshot' => [
                'requested_by_user_id' => $request->user()->id,
                'execution_package_approved' => true,
                'server_execution_switch' => true,
                'server_paused_write_switch' => true,
                'single_image_v1_only' => true,
                'validate_only_before_each_create' => true,
                'all_delivery_objects_must_start_paused' => true,
                'rollback_on_partial_failure' => true,
                'activation_endpoint_exists' => false,
                'activation_allowed' => false,
                'real_money_activation_allowed' => false,
            ],
        ]);

        ExecutePaidGrowthMetaPausedJob::dispatch(
            (int) $tenant->id,
            (int) $package->id,
            (int) $execution->id,
        );

        return response()->json([
            'data' => $this->row($execution),
        ], 202);
    }

    public function sync(
        Request $request,
        Tenant $tenant,
        PaidGrowthMetaExecution $execution,
        MonitorPaidGrowthMetaPausedExecution $monitor,
    ): JsonResponse {
        $this->ensureCanManage($request, $tenant);
        $this->ensureTenantExecution($tenant, $execution);

        abort_unless(
            config(
                'social.openai.paid_growth.paused_safety_monitor_enabled',
                true,
            ) === true,
            422,
            'Meta PAUSED safety monitor is disabled.',
        );

        try {
            $execution = $monitor->sync($tenant, $execution);
        } catch (RuntimeException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
            ], 422);
        }

        return response()->json([
            'data' => $this->row($execution),
        ]);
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
            'daily_budget' => ['required', 'numeric', 'min:0'],
            'currency' => ['required', 'string', 'max:8'],
        ]);

        try {
            $event = $activator->activate(
                $tenant,
                $execution,
                $request->user(),
                $validated,
            );
        } catch (RuntimeException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
            ], 422);
        }

        return response()->json([
            'data' => [
                'execution' => $this->row(
                    $execution->refresh()->load([
                        'latestPerformanceSnapshot',
                        'latestActivationEvent.requestedBy:id,name',
                    ]),
                ),
                'activation_event' => $this->activationEventRow($event),
            ],
        ]);
    }

    public function performance(
        Request $request,
        Tenant $tenant,
        PaidGrowthMetaExecution $execution,
        CapturePaidGrowthMetaPerformance $capture,
    ): JsonResponse {
        $this->ensureCanManage($request, $tenant);
        $this->ensureTenantExecution($tenant, $execution);

        try {
            $snapshot = $capture->capture($tenant, $execution);
        } catch (RuntimeException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
            ], 422);
        }

        $execution->setRelation(
            'latestPerformanceSnapshot',
            $snapshot,
        );

        return response()->json([
            'data' => [
                'execution' => $this->row($execution),
                'snapshot' => $this->performanceSnapshotRow($snapshot),
            ],
        ]);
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
            $execution = $pauser->pause(
                $tenant,
                $execution,
                (string) $validated['reason'],
                (int) $request->user()->id,
            );
        } catch (RuntimeException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
            ], 422);
        }

        return response()->json([
            'data' => $this->row($execution),
        ]);
    }

    public function emergencyDelete(
        Request $request,
        Tenant $tenant,
        PaidGrowthMetaExecution $execution,
        MonitorPaidGrowthMetaPausedExecution $monitor,
    ): JsonResponse {
        $this->ensureCanManage($request, $tenant);
        $this->ensureTenantExecution($tenant, $execution);

        $validated = $request->validate([
            'confirm_uuid' => ['required', 'string', 'max:64'],
        ]);

        abort_unless(
            hash_equals(
                (string) $execution->uuid,
                trim((string) $validated['confirm_uuid']),
            ),
            422,
            'Emergency delete confirmation does not match this Meta execution.',
        );

        $execution = $monitor->emergencyDelete(
            $tenant,
            $execution,
            (int) $request->user()->id,
        );

        return response()->json([
            'data' => $this->row($execution),
        ]);
    }

    /** @return array<string,mixed> */
    private function row(PaidGrowthMetaExecution $execution): array
    {
        $execution->loadMissing([
            'package:id,uuid,paid_growth_ad_draft_id,status,version,approved_at',
            'createdBy:id,name',
            'latestPerformanceSnapshot',
            'latestActivationEvent.requestedBy:id,name',
        ]);

        return [
            'id' => $execution->id,
            'uuid' => $execution->uuid,
            'status' => $execution->status,
            'mode' => $execution->mode,
            'package_id' => $execution->paid_growth_execution_package_id,
            'package_uuid' => $execution->package?->uuid,
            'graph_version' => $execution->graph_version,
            'ad_account_id' => $execution->ad_account_id,
            'source_asset_id' => $execution->source_asset_id,
            'image_hash' => $execution->image_hash,
            'campaign_id' => $execution->campaign_id,
            'adset_id' => $execution->adset_id,
            'creative_id' => $execution->creative_id,
            'ad_id' => $execution->ad_id,
            'preflight' => $execution->preflight ?? [],
            'responses' => $execution->responses ?? [],
            'remote_status' => $execution->remote_status ?? [],
            'last_remote_synced_at' => $execution->last_remote_synced_at?->toIso8601String(),
            'safety_violation_at' => $execution->safety_violation_at?->toIso8601String(),
            'remote_deleted_at' => $execution->remote_deleted_at?->toIso8601String(),
            'remote_delete_audit' => $execution->remote_delete_audit ?? [],
            'rollback' => $execution->rollback ?? [],
            'safety_snapshot' => $execution->safety_snapshot ?? [],
            'error' => $execution->error,
            'created_by' => $execution->createdBy ? [
                'id' => $execution->createdBy->id,
                'name' => $execution->createdBy->name,
            ] : null,
            'started_at' => $execution->started_at?->toIso8601String(),
            'completed_at' => $execution->completed_at?->toIso8601String(),
            'latest_performance_snapshot' => $execution->latestPerformanceSnapshot
                ? $this->performanceSnapshotRow(
                    $execution->latestPerformanceSnapshot,
                )
                : null,
            'latest_activation_event' => $execution->latestActivationEvent
                ? $this->activationEventRow(
                    $execution->latestActivationEvent,
                )
                : null,
            'created_at' => $execution->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string,mixed> */
    private function activationEventRow($event): array
    {
        $event->loadMissing('requestedBy:id,name');

        return [
            'id' => $event->id,
            'uuid' => $event->uuid,
            'status' => $event->status,
            'confirmation_snapshot' => $event->confirmation_snapshot ?? [],
            'preflight_snapshot' => $event->preflight_snapshot ?? [],
            'remote_statuses' => $event->remote_statuses ?? [],
            'result' => $event->result ?? [],
            'error' => $event->error,
            'requested_by' => $event->requestedBy ? [
                'id' => $event->requestedBy->id,
                'name' => $event->requestedBy->name,
            ] : null,
            'activated_at' => $event->activated_at?->toIso8601String(),
            'rolled_back_at' => $event->rolled_back_at?->toIso8601String(),
            'created_at' => $event->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string,mixed> */
    private function performanceSnapshotRow($snapshot): array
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
