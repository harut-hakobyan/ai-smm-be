<?php
declare(strict_types=1);

namespace App\Jobs;

use App\Models\SocialContentCalendarPlan;
use App\Models\SocialVisualGenerationRun;
use App\Models\Tenant;
use App\Services\Social\RunVisualAssetPipeline;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Throwable;

final class RunVisualAssetPipelineJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 1100;

    public function __construct(
        public readonly int $tenantId,
        public readonly int $visualGenerationRunId,
    ) {
    }

    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('visual-pipeline-tenant-'.$this->tenantId))
                ->expireAfter(1200),
        ];
    }

    public function handle(RunVisualAssetPipeline $pipeline): void
    {
        $tenant = Tenant::query()->find($this->tenantId);
        $run = SocialVisualGenerationRun::query()
            ->where('tenant_id', $this->tenantId)
            ->find($this->visualGenerationRunId);

        if (! $tenant || ! $run || $run->status !== 'queued') {
            return;
        }

        $plan = SocialContentCalendarPlan::query()
            ->where('tenant_id', $this->tenantId)
            ->whereKey($run->calendar_plan_id)
            ->where('status', 'active')
            ->first();

        if (! $plan) {
            $run->forceFill([
                'status' => 'failed',
                'error' => 'The active calendar plan is unavailable.',
                'completed_at' => now(),
            ])->save();

            return;
        }

        $pipeline->run($tenant, $plan, $run);
    }

    public function failed(?Throwable $exception): void
    {
        SocialVisualGenerationRun::query()
            ->where('tenant_id', $this->tenantId)
            ->whereKey($this->visualGenerationRunId)
            ->whereNotIn('status', ['completed', 'failed'])
            ->update([
                'status' => 'failed',
                'error' => mb_substr(
                    $exception?->getMessage() ?? 'Visual pipeline failed.',
                    0,
                    4000,
                ),
                'completed_at' => now(),
            ]);
    }
}
