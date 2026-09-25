<?php
declare(strict_types=1);

namespace App\Jobs;

use App\Models\Tenant;
use App\Services\Social\PlanTenantSocialExperiment;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

final class PlanTenantSocialExperimentJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 180;

    public function __construct(public readonly int $tenantId) {}

    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('social-experiment-plan-'.$this->tenantId))
                ->expireAfter(240),
        ];
    }

    public function handle(PlanTenantSocialExperiment $planner): void
    {
        if (config('social.openai.experiments.enabled') !== true) {
            return;
        }

        $tenant = Tenant::query()
            ->with('settings')
            ->where('status', 'active')
            ->find($this->tenantId);

        if (! $tenant
            || ($tenant->settings && ! $tenant->settings->agentEnabled('experiments'))) {
            return;
        }

        $planner->plan($tenant);
    }
}
