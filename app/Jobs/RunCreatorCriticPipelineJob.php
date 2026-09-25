<?php
declare(strict_types=1);

namespace App\Jobs;

use App\Models\SmmDirectorRun;
use App\Models\SocialContentGenerationRun;
use App\Models\Tenant;
use App\Services\Social\RunCreatorCriticPipeline;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Throwable;

final class RunCreatorCriticPipelineJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 1100;

    public function __construct(
        public readonly int $tenantId,
        public readonly int $generationRunId,
    ) {
    }

    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('creator-critic-tenant-'.$this->tenantId))
                ->expireAfter(1160),
        ];
    }

    public function handle(RunCreatorCriticPipeline $pipeline): void
    {
        $tenant = Tenant::query()->find($this->tenantId);
        $run = SocialContentGenerationRun::query()
            ->where('tenant_id', $this->tenantId)
            ->find($this->generationRunId);

        if (! $tenant || ! $run || $run->status !== 'queued') {
            return;
        }

        $directorRun = SmmDirectorRun::query()
            ->where('tenant_id', $this->tenantId)
            ->whereKey($run->smm_director_run_id)
            ->where('status', 'completed')
            ->first();

        if (! $directorRun) {
            $run->forceFill([
                'status' => 'failed',
                'error' => 'The associated Director run is not available or not completed.',
                'completed_at' => now(),
            ])->save();

            return;
        }

        $pipeline->run($tenant, $directorRun, $run);
    }

    public function failed(?Throwable $exception): void
    {
        SocialContentGenerationRun::query()
            ->where('tenant_id', $this->tenantId)
            ->whereKey($this->generationRunId)
            ->whereNotIn('status', ['completed', 'failed'])
            ->update([
                'status' => 'failed',
                'error' => mb_substr(
                    $exception?->getMessage() ?? 'Creator/Critic pipeline failed.',
                    0,
                    4000,
                ),
                'completed_at' => now(),
            ]);
    }
}
