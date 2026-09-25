<?php
declare(strict_types=1);

namespace App\Jobs;

use App\Models\SocialMediaItem;
use App\Services\Social\AnalyzeTenantSocialMediaVisual;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

final class AnalyzeSocialMediaVisualJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;
    public int $timeout = 150;

    public function __construct(
        public readonly int $tenantId,
        public readonly int $mediaId,
    ) {}

    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('social-visual-analysis-'.$this->mediaId))
                ->expireAfter(180),
        ];
    }

    public function handle(AnalyzeTenantSocialMediaVisual $analyzer): void
    {
        if (config('social.openai.visual.intelligence_enabled') !== true) {
            return;
        }

        $media = SocialMediaItem::query()
            ->where('tenant_id', $this->tenantId)
            ->where('platform', 'instagram')
            ->whereKey($this->mediaId)
            ->first();

        if (! $media || $media->visualProfile()->exists()) {
            return;
        }

        $analyzer->analyze($media);
    }
}
