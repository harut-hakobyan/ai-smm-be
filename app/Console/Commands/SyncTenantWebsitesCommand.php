<?php
declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\SyncTenantWebsiteJob;
use App\Models\Tenant;
use Illuminate\Console\Command;

final class SyncTenantWebsitesCommand extends Command
{
    protected $signature = 'social:sync-websites {--tenant=}';
    protected $description = 'Queue website content/media sync for due active tenants.';

    public function handle(): int
    {
        $query = Tenant::query()
            ->with(['settings', 'businessProfile'])
            ->where('status', 'active')
            ->whereHas('businessProfile', fn ($q) => $q->whereNotNull('website'));

        if ($this->option('tenant')) {
            $query->whereKey((int) $this->option('tenant'));
        }

        $queued = 0;

        foreach ($query->get() as $tenant) {
            if (! filled($tenant->businessProfile?->website)) {
                continue;
            }

            $settings = $tenant->settings;
            if ($settings && $settings->website_auto_sync === false) {
                continue;
            }

            if ($settings && in_array($settings->website_last_sync_status, ['queued', 'running'], true)) {
                continue;
            }

            $interval = max(3, (int) ($settings?->website_sync_interval_hours ?? 24));
            $last = $settings?->website_last_attempted_at;

            if ($last !== null && $last->greaterThan(now()->subHours($interval))) {
                continue;
            }

            $tenant->settings()->updateOrCreate(
                ['tenant_id' => $tenant->id],
                [
                    'website_last_attempted_at' => now(),
                    'website_last_sync_status' => 'queued',
                    'website_last_sync_error' => null,
                ],
            );

            SyncTenantWebsiteJob::dispatch((int) $tenant->id);
            $queued++;
        }

        $this->info('Queued '.$queued.' tenant website sync job(s).');

        return self::SUCCESS;
    }
}
