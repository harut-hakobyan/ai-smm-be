<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Jobs\RunTenantAutopilotJob;
use App\Models\SocialAssetRequest;
use App\Models\SocialAutopilotRun;
use App\Models\SocialAutopilotStep;
use App\Models\SocialSourceAsset;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;

final class FulfillDirectorAssetRequests
{
    public function __construct(
        private readonly DirectorAssetRequestMatcher $matcher,
        private readonly TrackAgentActivity $activity,
    ) {}

    public function evaluateAsset(SocialSourceAsset $asset): void
    {
        $metadata = is_array($asset->metadata) ? $asset->metadata : [];
        $explicitRequestId = is_numeric($metadata['asset_request_id'] ?? null)
            ? (int) $metadata['asset_request_id']
            : null;

        if ($explicitRequestId
            && $asset->status === 'active'
            && $asset->ai_enabled === true) {
            $directRequest = SocialAssetRequest::query()
                ->where('tenant_id', $asset->tenant_id)
                ->where('status', 'waiting')
                ->where('asset_type', $asset->asset_type)
                ->whereKey($explicitRequestId)
                ->first();

            if ($directRequest) {
                $this->fulfillWithAsset($directRequest, $asset);

                return;
            }
        }

        $requests = SocialAssetRequest::query()
            ->where('tenant_id', $asset->tenant_id)
            ->where('status', 'waiting')
            ->where('asset_type', $asset->asset_type)
            ->get();

        foreach ($requests as $request) {
            if (! $this->matcher->matchesRequest($request, $asset)) {
                continue;
            }

            $this->fulfillWithAsset($request, $asset);
        }
    }

    private function fulfillWithAsset(
        SocialAssetRequest $request,
        SocialSourceAsset $asset,
    ): void {
        $resumeRunId = DB::transaction(function () use ($request, $asset): ?int {
            $locked = SocialAssetRequest::query()
                ->whereKey($request->id)
                ->lockForUpdate()
                ->first();

            if (! $locked || $locked->status !== 'waiting') {
                return null;
            }

            $ids = collect(is_array($locked->fulfilled_asset_ids)
                ? $locked->fulfilled_asset_ids
                : [])
                ->map(static fn ($id): int => (int) $id)
                ->filter()
                ->push((int) $asset->id)
                ->unique()
                ->values();

            $fulfilled = $ids->count() >= max(1, (int) $locked->quantity);

            $locked->forceFill([
                'fulfilled_asset_ids' => $ids->all(),
                'status' => $fulfilled ? 'fulfilled' : 'waiting',
                'fulfilled_at' => $fulfilled ? now() : null,
            ])->save();

            if (! $fulfilled || ! $locked->social_autopilot_run_id) {
                return null;
            }

            $stillWaiting = SocialAssetRequest::query()
                ->where('social_autopilot_run_id', $locked->social_autopilot_run_id)
                ->where('status', 'waiting')
                ->exists();

            if ($stillWaiting) {
                return null;
            }

            $run = SocialAutopilotRun::query()
                ->whereKey($locked->social_autopilot_run_id)
                ->lockForUpdate()
                ->first();

            if (! $run || $run->status !== 'waiting_for_asset') {
                return null;
            }

            $step = SocialAutopilotStep::query()
                ->where('social_autopilot_run_id', $run->id)
                ->where('stage', 'asset_check')
                ->lockForUpdate()
                ->first();

            if (! $step || $step->status !== 'waiting_for_asset') {
                return null;
            }

            $fulfilledRows = SocialAssetRequest::query()
                ->where('social_autopilot_run_id', $run->id)
                ->where('smm_director_run_id', $locked->smm_director_run_id)
                ->get();

            $step->forceFill([
                'status' => 'completed',
                'result' => [
                    'status' => 'fulfilled',
                    'required' => $fulfilledRows->count(),
                    'waiting' => 0,
                    'asset_requests' => $fulfilledRows->map(static fn (SocialAssetRequest $row): array => [
                        'id' => $row->id,
                        'status' => $row->status,
                        'subject' => $row->subject,
                        'fulfilled_asset_ids' => $row->fulfilled_asset_ids ?? [],
                    ])->values()->all(),
                ],
                'error' => null,
                'completed_at' => now(),
            ])->save();

            $run->forceFill([
                'status' => 'queued',
                'error' => null,
                'completed_at' => null,
            ])->save();

            return (int) $run->id;
        });

        $fresh = $request->fresh();
        if ($fresh?->status === 'fulfilled' && $fresh->social_autopilot_run_id) {
            $run = SocialAutopilotRun::query()->find($fresh->social_autopilot_run_id);
            $tenant = Tenant::query()->find($fresh->tenant_id);
            $step = $run?->steps()->where('stage', 'asset_check')->first();

            if ($run && $tenant) {
                $this->activity->record(
                    $tenant,
                    $run,
                    $step,
                    'director',
                    'asset_fulfilled',
                    'Requested media received',
                    sprintf(
                        'Media Intelligence matched the uploaded asset to “%s”.',
                        $fresh->subject,
                    ),
                    ['asset_request_id' => $fresh->id],
                    ['fulfilled_asset_ids' => $fresh->fulfilled_asset_ids ?? []],
                    ['handoff_to' => $resumeRunId ? 'campaign_planner' : 'human'],
                );
            }
        }

        if ($resumeRunId !== null) {
            RunTenantAutopilotJob::dispatch((int) $asset->tenant_id, $resumeRunId);
        }
    }
}
