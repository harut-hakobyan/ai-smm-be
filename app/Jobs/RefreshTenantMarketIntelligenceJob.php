<?php
declare(strict_types=1);

namespace App\Jobs;

use App\Models\Tenant;
use App\Services\Social\ManageTenantMarketIntelligence;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

final class RefreshTenantMarketIntelligenceJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 600;

    public function __construct(public readonly int $tenantId) {}

    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('market-intelligence-job-'.$this->tenantId))
                ->expireAfter(660),
        ];
    }

    public function handle(ManageTenantMarketIntelligence $service): void
    {
        if (config('social.openai.market.enabled') !== true) {
            return;
        }

        $tenant = Tenant::query()
            ->with(['settings', 'businessProfile'])
            ->where('status', 'active')
            ->find($this->tenantId);

        if (! $tenant
            || ! $tenant->businessProfile
            || ($tenant->settings
                && ! $tenant->settings->agentEnabled('market_intelligence'))) {
            return;
        }

        $service->refreshIfNeeded($tenant, false, 'scheduled');
    }
}
