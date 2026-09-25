<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Jobs\RunTenantAutopilotJob;
use App\Models\SocialAutopilotRun;
use App\Models\SocialAutopilotStep;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class ResumeTenantAutopilot
{
    public function __construct(
        private readonly ResolveTenantSmmCapabilities $capabilities,
    ) {}

    public function resume(
        Tenant $tenant,
        SocialAutopilotRun $run,
        array $request = [],
    ): SocialAutopilotRun {
        if ($run->tenant_id !== $tenant->id) {
            throw new RuntimeException(
                'Autopilot run does not belong to this tenant.',
            );
        }

        if ($run->status !== 'failed') {
            throw new RuntimeException(
                'Only a failed Autopilot run can be resumed.',
            );
        }

        $resolved = $this->capabilities->resolve($tenant);

        if ($resolved['autopilot_enabled'] !== true) {
            throw new RuntimeException(
                'Autopilot is disabled for this tenant.',
            );
        }

        $requiredStages = [
            'instagram_sync',
            'director',
            'creator',
            'critic',
            'visual_creator',
            'visual_critic',
        ];

        $missingStages = collect($requiredStages)
            ->reject(static fn (string $stage): bool =>
                ($resolved['stages'][$stage] ?? false) === true
            )
            ->values()
            ->all();

        if ($missingStages !== []) {
            throw new RuntimeException(
                'Autopilot prerequisites are not ready: '
                .implode(', ', $missingStages).'.',
            );
        }

        DB::transaction(function () use (
            $tenant,
            $run,
            $resolved,
            $request,
        ): void {
            Tenant::query()
                ->whereKey($tenant->id)
                ->lockForUpdate()
                ->firstOrFail();

            $activeOther = SocialAutopilotRun::query()
                ->where('tenant_id', $tenant->id)
                ->where('id', '!=', $run->id)
                ->whereIn('status', ['queued', 'running'])
                ->exists();

            if ($activeOther) {
                throw new RuntimeException(
                    'Another Autopilot run is already active for this tenant.',
                );
            }

            $lockedRun = SocialAutopilotRun::query()
                ->where('tenant_id', $tenant->id)
                ->whereKey($run->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedRun->status !== 'failed') {
                throw new RuntimeException(
                    'Autopilot run is no longer in a resumable state.',
                );
            }

            $failedStep = SocialAutopilotStep::query()
                ->where('tenant_id', $tenant->id)
                ->where('social_autopilot_run_id', $lockedRun->id)
                ->where('status', 'failed')
                ->orderBy('sequence')
                ->lockForUpdate()
                ->first();

            if (! $failedStep) {
                throw new RuntimeException(
                    'Failed Autopilot run has no failed stage to resume.',
                );
            }

            $failedStep->forceFill([
                'status' => 'pending',
                'request' => [
                    ...($failedStep->request ?? []),
                    'resume' => $request,
                    'resumed_at' => now()->toIso8601String(),
                ],
                'error' => null,
                'started_at' => null,
                'completed_at' => null,
            ])->save();

            $lockedRun->forceFill([
                'status' => 'queued',
                'mode' => (string) $resolved['mode'],
                'capability_snapshot' => $resolved,
                'request' => [
                    ...($lockedRun->request ?? []),
                    'resume' => $request,
                    'last_resumed_at' => now()->toIso8601String(),
                ],
                'error' => null,
                'completed_at' => null,
            ])->save();
        });

        RunTenantAutopilotJob::dispatch(
            (int) $tenant->id,
            (int) $run->id,
        );

        return SocialAutopilotRun::query()
            ->where('tenant_id', $tenant->id)
            ->with('steps')
            ->findOrFail($run->id);
    }
}
