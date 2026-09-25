<?php
declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\RefreshTenantTrendIntelligenceJob;
use App\Models\SocialConnection;
use App\Models\Tenant;
use Illuminate\Console\Command;

final class RefreshTenantTrendsCommand extends Command
{
    protected $signature = 'social:refresh-trends {--tenant=}';
    protected $description = 'Queue external trend intelligence refresh for active Instagram tenants.';

    public function handle(): int
    {
        if (config('social.openai.trends.enabled') !== true) {
            $this->line('Trend intelligence is disabled.');

            return self::SUCCESS;
        }

        if (! filled(config('social.openai.api_key'))) {
            $this->warn('OpenAI API key is not configured.');

            return self::SUCCESS;
        }

        $tenantIds = SocialConnection::query()
            ->where('platform', 'instagram')
            ->where('status', 'active')
            ->when(
                $this->option('tenant'),
                fn ($query, $tenant) => $query->where('tenant_id', (int) $tenant),
            )
            ->pluck('tenant_id')
            ->unique()
            ->values();

        $queued = 0;

        foreach ($tenantIds as $tenantId) {
            $tenant = Tenant::query()->with('settings')->find((int) $tenantId);
            if (! $tenant || ($tenant->settings && ! $tenant->settings->agentEnabled('trend_intelligence'))) {
                continue;
            }

            RefreshTenantTrendIntelligenceJob::dispatch((int) $tenantId);
            $queued++;
        }

        $this->info('Queued '.$queued.' tenant trend refresh job(s).');

        return self::SUCCESS;
    }
}
