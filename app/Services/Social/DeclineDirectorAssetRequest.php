<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Jobs\RunTenantAutopilotJob;
use App\Models\SocialAssetRequest;
use App\Models\SocialAutopilotRun;
use App\Models\SocialAutopilotStep;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class DeclineDirectorAssetRequest
{
    public function __construct(
        private readonly TrackAgentActivity $activity,
    ) {}

    public function decline(
        Tenant $tenant,
        SocialAssetRequest $request,
        ?int $userId = null,
    ): SocialAssetRequest {
        if ($request->tenant_id !== $tenant->id || $request->status !== 'waiting') {
            throw new RuntimeException('This asset request is no longer waiting for media.');
        }

        $runId = DB::transaction(function () use ($tenant, $request, $userId): int {
            $locked = SocialAssetRequest::query()
                ->where('tenant_id', $tenant->id)
                ->whereKey($request->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== 'waiting' || ! $locked->social_autopilot_run_id) {
                throw new RuntimeException('This asset request is no longer waiting for media.');
            }

            $run = SocialAutopilotRun::query()
                ->where('tenant_id', $tenant->id)
                ->whereKey($locked->social_autopilot_run_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($run->status !== 'waiting_for_asset') {
                throw new RuntimeException('The related Autopilot run is no longer waiting for media.');
            }

            $locked->forceFill([
                'status' => 'declined',
                'declined_at' => now(),
            ])->save();

            SocialAssetRequest::query()
                ->where('social_autopilot_run_id', $run->id)
                ->where('smm_director_run_id', $locked->smm_director_run_id)
                ->where('status', 'waiting')
                ->update([
                    'status' => 'superseded',
                    'updated_at' => now(),
                ]);

            $directorStep = SocialAutopilotStep::query()
                ->where('social_autopilot_run_id', $run->id)
                ->where('stage', 'director')
                ->lockForUpdate()
                ->firstOrFail();
            $assetStep = SocialAutopilotStep::query()
                ->where('social_autopilot_run_id', $run->id)
                ->where('stage', 'asset_check')
                ->lockForUpdate()
                ->firstOrFail();

            $directorRequest = is_array($directorStep->request) ? $directorStep->request : [];
            unset($directorRequest['director_run_id'], $directorRequest['director_run_checkpointed_at']);

            $directorStep->forceFill([
                'status' => 'pending',
                'request' => [
                    ...$directorRequest,
                    'replanned_after_asset_decline_at' => now()->toIso8601String(),
                ],
                'result' => null,
                'error' => null,
                'started_at' => null,
                'completed_at' => null,
            ])->save();

            $assetStep->forceFill([
                'status' => 'pending',
                'request' => [],
                'result' => null,
                'error' => null,
                'started_at' => null,
                'completed_at' => null,
            ])->save();

            $runRequest = is_array($run->request) ? $run->request : [];
            $run->forceFill([
                'status' => 'queued',
                'request' => [
                    ...$runRequest,
                    'asset_replan_context' => [
                        'declined_asset_request_id' => $locked->id,
                        'unavailable_subject' => $locked->subject,
                        'asset_type' => $locked->asset_type,
                        'reason' => 'Human explicitly said the requested media cannot be provided. Re-plan this strategy instead of waiting for the same asset.',
                        'declined_by_user_id' => $userId,
                        'declined_at' => now()->toIso8601String(),
                    ],
                ],
                'error' => null,
                'completed_at' => null,
            ])->save();

            return (int) $run->id;
        });

        $run = SocialAutopilotRun::query()->findOrFail($runId);
        $step = $run->steps()->where('stage', 'asset_check')->first();

        $this->activity->record(
            $tenant,
            $run,
            $step,
            'director',
            'asset_declined',
            'Requested media unavailable',
            sprintf(
                'Human cannot provide “%s”. Director will re-plan this strategy.',
                $request->subject,
            ),
            ['asset_request_id' => $request->id],
            ['action' => 'replan'],
            ['handoff_to' => 'director'],
        );

        RunTenantAutopilotJob::dispatch((int) $tenant->id, $runId);

        return $request->fresh();
    }
}
