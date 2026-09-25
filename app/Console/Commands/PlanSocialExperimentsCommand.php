<?php
declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\PlanTenantSocialExperimentJob;
use App\Models\SocialConnection;
use App\Models\SocialExperiment;
use App\Models\Tenant;
use Illuminate\Console\Command;

final class PlanSocialExperimentsCommand extends Command
{
    protected $signature = 'social:plan-experiments {--tenant=}';
    protected $description = 'Queue controlled Smart SMM experiment planning for eligible tenants.';

    public function handle(): int
    {
        if (config('social.openai.experiments.enabled') !== true) {
            $this->line('Social experiments are disabled.');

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
            if (! $tenant || ($tenant->settings && ! $tenant->settings->agentEnabled('experiments'))) {
                continue;
            }

            $running = SocialExperiment::query()
                ->where('tenant_id', (int) $tenantId)
                ->where('status', 'running')
                ->exists();

            if ($running) {
                continue;
            }

            PlanTenantSocialExperimentJob::dispatch((int) $tenantId);
            $queued++;
        }

        $this->info("Queued {$queued} experiment planning job(s).");

        return self::SUCCESS;
    }
}
