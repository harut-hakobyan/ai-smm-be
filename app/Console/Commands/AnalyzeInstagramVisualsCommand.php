<?php
declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\AnalyzeSocialMediaVisualJob;
use App\Models\SocialConnection;
use App\Models\SocialMediaItem;
use Illuminate\Console\Command;

final class AnalyzeInstagramVisualsCommand extends Command
{
    protected $signature = 'social:analyze-instagram-visuals {--tenant=} {--limit=12}';
    protected $description = 'Queue tenant-scoped visual intelligence analysis for Instagram media without profiles.';

    public function handle(): int
    {
        if (config('social.openai.visual.intelligence_enabled') !== true) {
            $this->line('Visual intelligence is disabled.');

            return self::SUCCESS;
        }

        if (! filled(config('social.openai.api_key'))) {
            $this->warn('OpenAI API key is not configured.');

            return self::SUCCESS;
        }

        $limit = max(1, min(50, (int) $this->option('limit')));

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
            $media = SocialMediaItem::query()
                ->where('tenant_id', (int) $tenantId)
                ->where('platform', 'instagram')
                ->whereDoesntHave('visualProfile')
                ->where(function ($query): void {
                    $query->whereNotNull('media_url')
                        ->orWhereNotNull('thumbnail_url');
                })
                ->latest('published_at')
                ->limit($limit)
                ->get(['id', 'tenant_id']);

            foreach ($media as $item) {
                AnalyzeSocialMediaVisualJob::dispatch(
                    (int) $item->tenant_id,
                    (int) $item->id,
                );
                $queued++;
            }
        }

        $this->info("Queued {$queued} Instagram visual analysis job(s).");

        return self::SUCCESS;
    }
}
