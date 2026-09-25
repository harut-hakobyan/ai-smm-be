<?php
declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\ImportTenantInstagramMediaJob;
use App\Models\SocialConnection;
use App\Models\SocialMediaItem;
use Illuminate\Console\Command;

final class ImportInstagramMediaLibraryCommand extends Command
{
    protected $signature = 'social:import-instagram-media {--tenant=} {--limit=20}';
    protected $description = 'Queue durable tenant media-library imports from synced Instagram media.';

    public function handle(): int
    {
        $limit = max(1, min(100, (int) $this->option('limit')));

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
            $items = SocialMediaItem::query()
                ->where('tenant_id', (int) $tenantId)
                ->where('platform', 'instagram')
                ->where(function ($query): void {
                    $query->whereNotNull('media_url')
                        ->orWhereNotNull('thumbnail_url');
                })
                ->latest('published_at')
                ->limit($limit)
                ->get(['id', 'tenant_id']);

            foreach ($items as $item) {
                ImportTenantInstagramMediaJob::dispatch(
                    (int) $item->tenant_id,
                    (int) $item->id,
                );
                $queued++;
            }
        }

        $this->info("Queued {$queued} Instagram media import job(s).");

        return self::SUCCESS;
    }
}
