<?php
declare(strict_types=1);

namespace App\Jobs;

use App\Models\SocialConnection;
use App\Services\Social\InstagramSyncService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class SyncInstagramConnectionJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;
    public int $timeout = 120;

    public function __construct(
        public readonly int $tenantId,
        public readonly int $connectionId,
    ) {
    }

    public function handle(InstagramSyncService $service): void
    {
        $connection = SocialConnection::query()
            ->where('tenant_id', $this->tenantId)
            ->where('platform', 'instagram')
            ->where('status', 'active')
            ->whereKey($this->connectionId)
            ->first();

        if (! $connection) {
            return;
        }

        $service->sync($connection);
    }
}
