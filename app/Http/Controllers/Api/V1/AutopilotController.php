<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\SocialAutopilotRun;
use App\Models\Tenant;
use App\Services\Social\ResolveTenantSmmCapabilities;
use App\Services\Social\ResumeTenantAutopilot;
use App\Services\Social\StartTenantAutopilot;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

final class AutopilotController extends Controller
{
    public function show(
        Tenant $tenant,
        ResolveTenantSmmCapabilities $capabilities,
    ): JsonResponse {
        $latest = SocialAutopilotRun::query()
            ->where('tenant_id', $tenant->id)
            ->with('steps')
            ->latest('id')
            ->first();

        $recent = SocialAutopilotRun::query()
            ->where('tenant_id', $tenant->id)
            ->latest('id')
            ->limit(10)
            ->get();

        return response()->json([
            'data' => [
                'capabilities' => $capabilities->resolve($tenant),
                'latest_run' => $latest ? $this->runRow($latest) : null,
                'recent_runs' => $recent
                    ->map(fn (SocialAutopilotRun $run): array => $this->runRow($run, false))
                    ->values()
                    ->all(),
            ],
        ]);
    }

    public function run(
        Request $request,
        Tenant $tenant,
        StartTenantAutopilot $autopilot,
    ): JsonResponse {
        $this->ensureCanManage($request, $tenant);

        try {
            $run = $autopilot->start(
                $tenant,
                'dashboard',
                [
                    'triggered_by_user_id' => $request->user()?->id,
                    'requested_at' => now()->toIso8601String(),
                ],
            );
        } catch (RuntimeException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
            ], 422);
        }

        return response()->json([
            'data' => $this->runRow($run),
        ], in_array($run->status, ['queued', 'running'], true) ? 202 : 200);
    }

    public function resume(
        Request $request,
        Tenant $tenant,
        int $run,
        ResumeTenantAutopilot $autopilot,
    ): JsonResponse {
        $this->ensureCanManage($request, $tenant);

        $row = SocialAutopilotRun::query()
            ->where('tenant_id', $tenant->id)
            ->whereKey($run)
            ->firstOrFail();

        try {
            $row = $autopilot->resume(
                $tenant,
                $row,
                [
                    'triggered_by_user_id' => $request->user()?->id,
                    'requested_at' => now()->toIso8601String(),
                ],
            );
        } catch (RuntimeException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
            ], 422);
        }

        return response()->json([
            'data' => $this->runRow($row),
        ], 202);
    }

    /** @return array<string,mixed> */
    private function runRow(
        SocialAutopilotRun $run,
        bool $withSteps = true,
    ): array {
        if ($withSteps) {
            $run->loadMissing('steps');
        }

        return [
            'id' => $run->id,
            'uuid' => $run->uuid,
            'status' => $run->status,
            'trigger' => $run->trigger,
            'mode' => $run->mode,
            'capability_snapshot' => $run->capability_snapshot ?? [],
            'request' => $run->request ?? [],
            'result' => $run->result ?? [],
            'error' => $run->error,
            'started_at' => $run->started_at?->toIso8601String(),
            'completed_at' => $run->completed_at?->toIso8601String(),
            'created_at' => $run->created_at?->toIso8601String(),
            'steps' => $withSteps
                ? $run->steps->map(static fn ($step): array => [
                    'id' => $step->id,
                    'sequence' => $step->sequence,
                    'stage' => $step->stage,
                    'status' => $step->status,
                    'attempt' => $step->attempt,
                    'request' => $step->request ?? [],
                    'result' => $step->result ?? [],
                    'error' => $step->error,
                    'started_at' => $step->started_at?->toIso8601String(),
                    'completed_at' => $step->completed_at?->toIso8601String(),
                ])->all()
                : [],
        ];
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
