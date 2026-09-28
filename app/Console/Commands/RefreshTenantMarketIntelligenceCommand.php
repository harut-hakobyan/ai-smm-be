<?php
declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\RefreshTenantMarketIntelligenceJob;
use App\Models\Tenant;
use Illuminate\Console\Command;

final class RefreshTenantMarketIntelligenceCommand extends Command
{
    protected $signature = 'social:refresh-market-intelligence {--tenant=}';
    protected $description = 'Queue due external market intelligence scans for active tenants.';

    public function handle(): int
    {
        if (config('social.openai.market.enabled') !== true) {
            $this->line('Market intelligence is disabled.');

            return self::SUCCESS;
        }

        if (! filled(config('social.openai.api_key'))) {
            $this->warn('OpenAI API key is not configured.');

            return self::SUCCESS;
        }

        $tenants = Tenant::query()
            ->where('status', 'active')
            ->whereHas('businessProfile')
            ->with('settings')
            ->when(
                $this->option('tenant'),
                fn ($query, $tenant) => $query->whereKey((int) $tenant),
            )
            ->get();

        $queued = 0;

        foreach ($tenants as $tenant) {
            if ($tenant->settings
                && ! $tenant->settings->agentEnabled('market_intelligence')) {
                continue;
            }

            RefreshTenantMarketIntelligenceJob::dispatch((int) $tenant->id);
            $queued++;
        }

        $this->info('Queued '.$queued.' tenant market intelligence job(s).');

        return self::SUCCESS;
    }
}
