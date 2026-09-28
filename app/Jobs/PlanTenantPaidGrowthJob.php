<?php
declare(strict_types=1);

namespace App\Jobs;

use App\Models\PaidGrowthRun;
use App\Models\Tenant;
use App\Services\Social\PlanTenantPaidGrowth;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Str;
use Throwable;

final class PlanTenantPaidGrowthJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 600;

    public function __construct(
        public readonly int $tenantId,
        public readonly int $runId,
    ) {}

    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('paid-growth-plan-'.$this->tenantId))
                ->expireAfter(660),
        ];
    }

    public function handle(PlanTenantPaidGrowth $planner): void
    {
        $tenant = Tenant::query()->findOrFail($this->tenantId);
        $run = PaidGrowthRun::query()
            ->where('tenant_id', $tenant->id)
            ->findOrFail($this->runId);

        $request = is_array($run->request) ? $run->request : [];
        $trigger = trim((string) ($request['trigger'] ?? $run->trigger ?? 'dashboard'));

        try {
            $planner->plan(
                tenant: $tenant,
                request: $request,
                trigger: $trigger !== '' ? $trigger : 'dashboard',
                existingRun: $run,
            );
        } catch (Throwable $exception) {
            if ($run->fresh()?->status !== 'failed') {
                $run->forceFill([
                    'status' => 'failed',
                    'error' => Str::limit($exception->getMessage(), 4000, ''),
                    'completed_at' => now(),
                ])->save();
            }

            report($exception);
        }
    }
}
