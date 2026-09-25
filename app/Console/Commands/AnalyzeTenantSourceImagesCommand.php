<?php
declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\AnalyzeTenantSourceImageJob;
use App\Models\SocialSourceAsset;
use App\Services\Social\AnalyzeTenantSourceImage;
use Illuminate\Console\Command;

final class AnalyzeTenantSourceImagesCommand extends Command
{
    protected $signature = 'social:analyze-source-images {--tenant=} {--limit=20}';
    protected $description = 'Queue visual intelligence analysis for tenant source-image assets.';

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

        $limit = max(1, min(60, (int) $this->option('limit')));

        $assets = SocialSourceAsset::query()
            ->where('status', 'active')
            ->where('ai_enabled', true)
            ->where('asset_type', 'image')
            ->when(
                $this->option('tenant'),
                fn ($query, $tenant) => $query->where('tenant_id', (int) $tenant),
            )
            ->latest('id')
            ->limit($limit * 10)
            ->get()
            ->filter(static function (SocialSourceAsset $asset): bool {
                $metadata = is_array($asset->metadata) ? $asset->metadata : [];

                $profile = is_array($metadata['image_profile'] ?? null)
                    ? $metadata['image_profile']
                    : null;

                return ! is_array($profile)
                    || (int) ($profile['profile_version'] ?? 1) < AnalyzeTenantSourceImage::PROFILE_VERSION;
            })
            ->take($limit)
            ->values();

        foreach ($assets as $asset) {
            AnalyzeTenantSourceImageJob::dispatch(
                (int) $asset->tenant_id,
                (int) $asset->id,
            );
        }

        $this->info('Queued '.$assets->count().' source-image analysis job(s).');

        return self::SUCCESS;
    }
}
