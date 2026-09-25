<?php
declare(strict_types=1);

namespace App\Jobs;

use App\Models\SocialMediaItem;
use App\Models\Tenant;
use App\Services\Social\ImportInstagramMediaToTenantLibrary;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

final class ImportTenantInstagramMediaJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;
    public int $timeout = 300;

    public function __construct(
        public readonly int $tenantId,
        public readonly int $mediaId,
    ) {}

    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('tenant-media-import-'.$this->tenantId.'-'.$this->mediaId))
                ->expireAfter(360),
        ];
    }

    public function handle(ImportInstagramMediaToTenantLibrary $importer): void
    {
        $tenant = Tenant::query()->where('status', 'active')->find($this->tenantId);
        $media = SocialMediaItem::query()
            ->where('tenant_id', $this->tenantId)
            ->where('platform', 'instagram')
            ->whereKey($this->mediaId)
            ->first();

        if (! $tenant || ! $media) {
            return;
        }

        $importer->import($tenant, $media);
    }
}
