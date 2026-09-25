<?php
declare(strict_types=1);

namespace App\Jobs;

use App\Models\SocialMediaItem;
use App\Services\Social\AnalyzeTenantSocialVideo;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

final class AnalyzeSocialMediaVideoJob implements ShouldQueue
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
            (new WithoutOverlapping('social-video-analysis-'.$this->mediaId))
                ->expireAfter(360),
        ];
    }

    public function handle(AnalyzeTenantSocialVideo $analyzer): void
    {
        if (config('social.openai.reels.intelligence_enabled') !== true) {
            return;
        }

        $media = SocialMediaItem::query()
            ->with('tenant.settings')
            ->where('tenant_id', $this->tenantId)
            ->where('platform', 'instagram')
            ->whereKey($this->mediaId)
            ->first();

        if (! $media
            || ($media->tenant?->settings
                && ! $media->tenant->settings->agentEnabled('reel_intelligence'))
            || $media->videoProfile()->exists()) {
            return;
        }

        $analyzer->analyze($media);
    }
}
