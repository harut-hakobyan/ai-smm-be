<?php
declare(strict_types=1);

namespace App\Jobs;

use App\Models\SmmDirectorRun;
use App\Models\Tenant;
use App\Services\Social\RunSmmDirector;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Throwable;

final class RunSmmDirectorJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 240;

    public function __construct(
        public readonly int $tenantId,
        public readonly int $runId,
    ) {
    }

    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('smm-director-tenant-'.$this->tenantId))
                ->expireAfter(300),
        ];
    }

    public function handle(RunSmmDirector $director): void
    {
        $tenant = Tenant::query()->find($this->tenantId);
        $run = SmmDirectorRun::query()
            ->where('tenant_id', $this->tenantId)
            ->find($this->runId);

        if (! $tenant || ! $run || $run->status !== 'queued') {
            return;
        }

        $director->run($tenant, $run);
    }

    public function failed(?Throwable $exception): void
    {
        SmmDirectorRun::query()
            ->where('tenant_id', $this->tenantId)
            ->whereKey($this->runId)
            ->whereNotIn('status', ['completed', 'failed'])
            ->update([
                'status' => 'failed',
                'error' => mb_substr(
                    $exception?->getMessage() ?? 'Director job failed.',
                    0,
                    4000,
                ),
                'completed_at' => now(),
            ]);
    }
}
