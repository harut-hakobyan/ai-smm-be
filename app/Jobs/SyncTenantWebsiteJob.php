<?php
declare(strict_types=1);

namespace App\Jobs;

use App\Models\Tenant;
use App\Services\Social\ImportWebsiteKnowledgeCandidates;
use App\Services\Social\SyncTenantWebsite;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Throwable;

final class SyncTenantWebsiteJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 900;

    public function __construct(
        public readonly int $tenantId,
        public readonly ?int $userId = null,
    ) {}

    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('tenant-website-sync-'.$this->tenantId))
                ->expireAfter(960),
        ];
    }

    public function handle(
        SyncTenantWebsite $mediaSync,
        ImportWebsiteKnowledgeCandidates $knowledgeImporter,
    ): void {
        $tenant = Tenant::query()
            ->with(['settings', 'businessProfile'])
            ->where('status', 'active')
            ->find($this->tenantId);

        if (! $tenant || ! filled($tenant->businessProfile?->website)) {
            return;
        }

        $settings = $tenant->settings()->firstOrCreate(
            ['tenant_id' => $tenant->id],
            [],
        );

        $settings->forceFill([
            'website_last_attempted_at' => now(),
            'website_last_sync_status' => 'running',
            'website_last_sync_error' => null,
        ])->save();

        try {
            $media = $mediaSync->sync($tenant);

            $knowledge = null;
            if ($this->userId !== null) {
                $user = \App\Models\User::query()->find($this->userId);
                if ($user) {
                    $knowledge = $knowledgeImporter->import($tenant, $user);
                }
            }

            $settings->forceFill([
                'website_last_synced_at' => now(),
                'website_last_sync_status' => 'completed',
                'website_last_sync_error' => null,
            ])->save();

            cache()->put(
                'tenant:'.$tenant->id.':website-sync-result',
                [
                    'media' => $media,
                    'knowledge' => $knowledge,
                    'completed_at' => now()->toIso8601String(),
                ],
                now()->addDays(7),
            );
        } catch (Throwable $exception) {
            $message = mb_substr($exception->getMessage(), 0, 4000);

            $settings->forceFill([
                'website_last_sync_status' => 'failed',
                'website_last_sync_error' => $message,
            ])->save();

            report($exception);

            throw $exception;
        }
    }
}
