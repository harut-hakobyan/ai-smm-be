<?php
declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\PaidGrowthMetaExecution;
use App\Models\Tenant;
use App\Services\Social\SyncPaidGrowthMetaExecution;
use Illuminate\Console\Command;
use Throwable;

final class SyncPaidGrowthMetaExecutionsCommand extends Command
{
    protected $signature = 'social:sync-paid-growth-meta {--tenant=} {--limit=100}';
    protected $description = 'Sync remote statuses and lifetime insights for Paid Growth Meta executions.';

    public function handle(
        SyncPaidGrowthMetaExecution $syncer,
    ): int {
        $limit = max(1, min(500, (int) $this->option('limit')));

        $executions = PaidGrowthMetaExecution::query()
            ->whereNotNull('ad_id')
            ->when(
                $this->option('tenant'),
                fn ($query, $tenant) => $query->where(
                    'tenant_id',
                    (int) $tenant,
                ),
            )
            ->latest('id')
            ->limit($limit)
            ->get();

        $synced = 0;
        $failed = 0;

        foreach ($executions as $execution) {
            $tenant = Tenant::query()
                ->where('status', 'active')
                ->find((int) $execution->tenant_id);

            if (! $tenant) {
                continue;
            }

            try {
                $snapshot = $syncer->sync($tenant, $execution);
                $synced++;

                $this->line(sprintf(
                    '[tenant %d execution %d] spend=%s impressions=%d clicks=%d ad=%s',
                    $tenant->id,
                    $execution->id,
                    (string) $snapshot->spend,
                    (int) $snapshot->impressions,
                    (int) $snapshot->clicks,
                    (string) ($snapshot->ad_effective_status ?? $snapshot->ad_status ?? 'unknown'),
                ));
            } catch (Throwable $exception) {
                report($exception);
                $failed++;
                $this->warn(sprintf(
                    '[tenant %d execution %d] %s',
                    $tenant->id,
                    $execution->id,
                    $exception->getMessage(),
                ));
            }
        }

        $this->info(sprintf(
            'Paid Growth Meta monitoring: %d synced, %d failed.',
            $synced,
            $failed,
        ));

        return $failed > 0 && $synced === 0
            ? self::FAILURE
            : self::SUCCESS;
    }
}
