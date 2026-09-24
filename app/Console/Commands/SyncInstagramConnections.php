<?php
declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\SyncInstagramConnectionJob;
use App\Models\SocialConnection;
use Illuminate\Console\Command;

final class SyncInstagramConnections extends Command
{
    protected $signature = 'social:sync-instagram {--tenant=} {--connection=}';
    protected $description = 'Queue Instagram data and performance syncs for active tenant connections.';

    public function handle(): int
    {
        $query = SocialConnection::query()
            ->where('platform', 'instagram')
            ->where('status', 'active')
            ->select(['id', 'tenant_id']);

        if ($tenantId = $this->option('tenant')) {
            $query->where('tenant_id', (int) $tenantId);
        }

        if ($connectionId = $this->option('connection')) {
            $query->whereKey((int) $connectionId);
        }

        $queued = 0;

        $query->orderBy('id')->chunkById(100, function ($connections) use (&$queued): void {
            foreach ($connections as $connection) {
                SyncInstagramConnectionJob::dispatch(
                    (int) $connection->tenant_id,
                    (int) $connection->id,
                );

                $queued++;
            }
        });

        $this->info("Queued {$queued} Instagram sync job(s).");

        return self::SUCCESS;
    }
}
