<?php
declare(strict_types=1);

namespace App\Jobs;

use App\Models\Tenant;
use App\Services\Social\RefreshTenantTrendIntelligence;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

final class RefreshTenantTrendIntelligenceJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 240;

    public function __construct(public readonly int $tenantId) {}

    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('social-trends-'.$this->tenantId))
                ->expireAfter(300),
        ];
    }

    public function handle(RefreshTenantTrendIntelligence $service): void
    {
        if (config('social.openai.trends.enabled') !== true) {
            return;
        }

        $tenant = Tenant::query()
            ->with('settings')
            ->where('status', 'active')
            ->find($this->tenantId);

        if (! $tenant
            || ($tenant->settings && ! $tenant->settings->agentEnabled('trend_intelligence'))) {
            return;
        }

        $service->refresh(
            $tenant,
            (int) config('social.openai.trends.lookback_days', 14),
        );
    }
}
