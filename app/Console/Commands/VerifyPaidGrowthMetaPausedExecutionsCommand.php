<?php
declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\PaidGrowthMetaExecution;
use App\Models\Tenant;
use App\Services\Social\MonitorPaidGrowthMetaPausedExecution;
use Illuminate\Console\Command;
use Throwable;

final class VerifyPaidGrowthMetaPausedExecutionsCommand extends Command
{
    protected $signature = 'social:verify-paid-growth-meta-paused {--limit=100}';

    protected $description = 'Verify AI-managed Meta delivery objects remain PAUSED and re-pause safety violations.';

    public function handle(
        MonitorPaidGrowthMetaPausedExecution $monitor,
    ): int {
        if (config(
            'social.openai.paid_growth.paused_safety_monitor_enabled',
            true,
        ) !== true) {
            $this->components->info(
                'Paid Growth Meta PAUSED safety monitor is disabled.',
            );

            return self::SUCCESS;
        }

        $limit = max(1, min(500, (int) $this->option('limit')));

        $executions = PaidGrowthMetaExecution::query()
            ->whereIn('status', ['completed', 'paused', 'safety_violation'])
            ->whereNull('remote_deleted_at')
            ->where(function ($query): void {
                $query
                    ->whereNotNull('campaign_id')
                    ->orWhereNotNull('adset_id')
                    ->orWhereNotNull('ad_id');
            })
            ->oldest('last_remote_synced_at')
            ->oldest('id')
            ->limit($limit)
            ->get();

        $checked = 0;
        $failed = 0;

        foreach ($executions as $execution) {
            $tenant = Tenant::query()->find($execution->tenant_id);

            if (! $tenant) {
                $failed++;
                continue;
            }

            try {
                $monitor->sync($tenant, $execution);
                $checked++;
            } catch (Throwable $exception) {
                report($exception);
                $failed++;

                $execution->forceFill([
                    'error' => mb_substr(
                        $exception->getMessage(),
                        0,
                        4000,
                    ),
                    'last_remote_synced_at' => now(),
                ])->save();
            }
        }

        $this->components->info(
            'Paid Growth Meta PAUSED safety monitor checked '
            .$checked.' execution(s); '.$failed.' failed.',
        );

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
