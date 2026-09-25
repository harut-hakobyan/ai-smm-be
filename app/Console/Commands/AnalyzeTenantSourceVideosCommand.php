<?php
declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\AnalyzeTenantSourceVideoJob;
use App\Models\SocialSourceAsset;
use App\Services\Social\AnalyzeTenantSourceVideo;
use Illuminate\Console\Command;

final class AnalyzeTenantSourceVideosCommand extends Command
{
    protected $signature = 'social:analyze-source-videos {--tenant=} {--limit=12}';
    protected $description = 'Queue Reel intelligence analysis for tenant source-video assets.';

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

        $limit = max(1, min(40, (int) $this->option('limit')));

        $assets = SocialSourceAsset::query()
            ->where('status', 'active')
            ->where('ai_enabled', true)
            ->where('asset_type', 'video')
            ->when(
                $this->option('tenant'),
                fn ($query, $tenant) => $query->where('tenant_id', (int) $tenant),
            )
            ->latest('id')
            ->limit($limit * 10)
            ->with('tenant.settings')
            ->get()
            ->filter(static function (SocialSourceAsset $asset): bool {
                if ($asset->tenant?->settings
                    && ! $asset->tenant->settings->agentEnabled('reel_intelligence')) {
                    return false;
                }

                $metadata = is_array($asset->metadata) ? $asset->metadata : [];

                $profile = is_array($metadata['video_profile'] ?? null)
                    ? $metadata['video_profile']
                    : null;

                return ! is_array($profile)
                    || (int) ($profile['profile_version'] ?? 1) < AnalyzeTenantSourceVideo::PROFILE_VERSION;
            })
            ->take($limit)
            ->values();

        foreach ($assets as $asset) {
            AnalyzeTenantSourceVideoJob::dispatch(
                (int) $asset->tenant_id,
                (int) $asset->id,
            );
        }

        $this->info('Queued '.$assets->count().' source-video analysis job(s).');

        return self::SUCCESS;
    }
}
