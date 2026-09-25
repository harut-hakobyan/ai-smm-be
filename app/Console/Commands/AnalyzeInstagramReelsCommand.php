<?php
declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\AnalyzeSocialMediaVideoJob;
use App\Models\SocialConnection;
use App\Models\SocialMediaItem;
use App\Models\Tenant;
use Illuminate\Console\Command;

final class AnalyzeInstagramReelsCommand extends Command
{
    protected $signature = 'social:analyze-instagram-reels {--tenant=} {--limit=8}';
    protected $description = 'Queue tenant-scoped Reel video intelligence analysis for Instagram media.';

    public function handle(): int
    {
        if (config('social.openai.reels.intelligence_enabled') !== true) {
            $this->line('Reel intelligence is disabled.');

            return self::SUCCESS;
        }

        if (! filled(config('social.openai.api_key'))) {
            $this->warn('OpenAI API key is not configured.');

            return self::SUCCESS;
        }

        $limit = max(1, min(30, (int) $this->option('limit')));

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
            $tenant = Tenant::query()->with('settings')->find((int) $tenantId);
            if (! $tenant || ($tenant->settings && ! $tenant->settings->agentEnabled('reel_intelligence'))) {
                continue;
            }

            $media = SocialMediaItem::query()
                ->where('tenant_id', (int) $tenantId)
                ->where('platform', 'instagram')
                ->where(function ($query): void {
                    $query
                        ->whereRaw('UPPER(media_type) = ?', ['VIDEO'])
                        ->orWhereRaw('UPPER(media_product_type) = ?', ['REELS']);
                })
                ->whereNotNull('media_url')
                ->whereDoesntHave('videoProfile')
                ->latest('published_at')
                ->limit($limit)
                ->get(['id', 'tenant_id']);

            foreach ($media as $item) {
                AnalyzeSocialMediaVideoJob::dispatch(
                    (int) $item->tenant_id,
                    (int) $item->id,
                );
                $queued++;
            }
        }

        $this->info("Queued {$queued} Reel video analysis job(s).");

        return self::SUCCESS;
    }
}
