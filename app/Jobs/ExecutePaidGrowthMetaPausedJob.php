<?php
declare(strict_types=1);

namespace App\Jobs;

use App\Models\PaidGrowthExecutionPackage;
use App\Models\PaidGrowthMetaExecution;
use App\Models\Tenant;
use App\Services\Social\ExecutePaidGrowthMetaPaused;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Throwable;

final class ExecutePaidGrowthMetaPausedJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 900;

    public function __construct(
        public readonly int $tenantId,
        public readonly int $packageId,
        public readonly int $executionId,
    ) {}

    public function middleware(): array
    {
        return [
            (new WithoutOverlapping(
                'paid-growth-meta-paused-'.$this->tenantId,
            ))->expireAfter(960),
        ];
    }

    public function handle(ExecutePaidGrowthMetaPaused $executor): void
    {
        $tenant = Tenant::query()->findOrFail($this->tenantId);

        $package = PaidGrowthExecutionPackage::query()
            ->where('tenant_id', $tenant->id)
            ->findOrFail($this->packageId);

        $execution = PaidGrowthMetaExecution::query()
            ->where('tenant_id', $tenant->id)
            ->findOrFail($this->executionId);

        try {
            $executor->execute($tenant, $package, $execution);
        } catch (Throwable $exception) {
            if ($execution->fresh()?->status === 'queued') {
                $execution->forceFill([
                    'status' => 'failed',
                    'error' => $exception->getMessage(),
                    'completed_at' => now(),
                ])->save();
            }

            report($exception);
        }
    }
}
