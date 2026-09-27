<?php
declare(strict_types=1);

namespace App\Jobs;

use App\Models\SocialSourceAsset;
use App\Services\Social\AnalyzeTenantSourceImage;
use App\Services\Social\FulfillDirectorAssetRequests;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

final class AnalyzeTenantSourceImageJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;
    public int $timeout = 180;

    public function __construct(
        public readonly int $tenantId,
        public readonly int $assetId,
    ) {}

    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('tenant-source-image-'.$this->assetId))
                ->expireAfter(240),
        ];
    }

    public function handle(
        AnalyzeTenantSourceImage $analyzer,
        FulfillDirectorAssetRequests $assetRequests,
    ): void
    {
        if (config('social.openai.visual.intelligence_enabled') !== true) {
            return;
        }

        $asset = SocialSourceAsset::query()
            ->where('tenant_id', $this->tenantId)
            ->where('status', 'active')
            ->where('ai_enabled', true)
            ->where('asset_type', 'image')
            ->whereKey($this->assetId)
            ->first();

        if (! $asset) {
            return;
        }

        $metadata = is_array($asset->metadata) ? $asset->metadata : [];
        $profile = is_array($metadata['image_profile'] ?? null)
            ? $metadata['image_profile']
            : null;

        if (is_array($profile)
            && (int) ($profile['profile_version'] ?? 1) >= AnalyzeTenantSourceImage::PROFILE_VERSION) {
            $assetRequests->evaluateAsset($asset);

            return;
        }

        $analyzer->analyze($asset);
        $assetRequests->evaluateAsset($asset->refresh());
    }
}
