<?php
declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\Social\RefreshTenantTrendIntelligence;
use Illuminate\Console\Command;
use Throwable;

final class RefreshTenantTrendsCommand extends Command
{
    protected $signature = 'social:refresh-trends {--tenant=} {--force}';
    protected $description = 'Refresh tenant-scoped public trend research for SMM strategy.';

    public function handle(RefreshTenantTrendIntelligence $refresh): int
    {
        $tenants = Tenant::query()
            ->where('status', 'active')
            ->when(
                $this->option('tenant'),
                fn ($query, $tenantId) => $query->whereKey((int) $tenantId),
            )
            ->orderBy('id')
            ->get();

        $failures = 0;

        foreach ($tenants as $tenant) {
            try {
                $result = $refresh->refresh($tenant, (bool) $this->option('force'));

                $this->line(sprintf(
                    'Tenant %d: %s; signals=%d; evidence=%d',
                    $tenant->id,
                    $result['status'] ?? 'unknown',
                    (int) ($result['signals'] ?? 0),
                    (int) ($result['evidence_items'] ?? 0),
                ));
            } catch (Throwable $exception) {
                report($exception);
                $failures++;
                $this->error('Tenant '.$tenant->id.': '.$exception->getMessage());
            }
        }

        return $failures > 0 ? self::FAILURE : self::SUCCESS;
    }
}
