<?php
declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\Social\RefreshSocialLearningPatterns;
use Illuminate\Console\Command;

final class RefreshSocialLearningCommand extends Command
{
    protected $signature = 'social:refresh-learning {--tenant=}';
    protected $description = 'Refresh tenant-scoped social performance learning patterns.';

    public function handle(RefreshSocialLearningPatterns $learning): int
    {
        $query = Tenant::query()->with('settings')->where('status', 'active');

        if ($tenantId = $this->option('tenant')) {
            $query->whereKey((int) $tenantId);
        }

        $total = 0;

        $query->orderBy('id')->each(function (Tenant $tenant) use ($learning, &$total): void {
            if ($tenant->settings && ! $tenant->settings->agentEnabled('learning')) {
                return;
            }

            if (! $tenant->socialConnections()
                ->where('platform', 'instagram')
                ->where('status', 'active')
                ->exists()) {
                return;
            }

            $result = $learning->refresh($tenant);
            $this->line(
                "{$tenant->id} {$tenant->name}: {$result['patterns']} patterns from {$result['media']} media",
            );
            $total++;
        });

        $this->info("Refreshed learning for {$total} tenant(s).");

        return self::SUCCESS;
    }
}
