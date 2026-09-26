<?php
declare(strict_types=1);

namespace App\Jobs;

use App\Models\SmmDirectorRun;
use App\Models\SocialContentGenerationRun;
use App\Models\Tenant;
use App\Services\Social\RunManualContentCreation;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Throwable;

final class RunManualContentCreationJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 1800;

    public function __construct(
        public readonly int $tenantId,
        public readonly int $generationRunId,
    ) {}

    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('manual-content-tenant-'.$this->tenantId))
                ->expireAfter(1860),
        ];
    }

    public function handle(RunManualContentCreation $creator): void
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
            ->whereNotNull('result')
            ->first();

        if (! $directorRun) {
            $run->forceFill([
                'status' => 'failed',
                'error' => 'The associated Director run is not available or not completed.',
                'completed_at' => now(),
            ])->save();

            return;
        }

        try {
            $creator->run($tenant, $directorRun, $run);
        } catch (Throwable $exception) {
            $run->forceFill([
                'status' => 'failed',
                'error' => mb_substr($exception->getMessage(), 0, 4000),
                'completed_at' => now(),
            ])->save();

            throw $exception;
        }
    }

    public function failed(?Throwable $exception): void
    {
        SocialContentGenerationRun::query()
            ->where('tenant_id', $this->tenantId)
            ->whereKey($this->generationRunId)
            ->where('status', '!=', 'failed')
            ->update([
                'status' => 'failed',
                'error' => mb_substr(
                    $exception?->getMessage() ?? 'Manual content creation failed.',
                    0,
                    4000,
                ),
                'completed_at' => now(),
            ]);
    }
}
