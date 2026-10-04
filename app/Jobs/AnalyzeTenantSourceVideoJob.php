<?php
declare(strict_types=1);

namespace App\Jobs;

use App\Models\SocialSourceAsset;
use App\Services\Social\AnalyzeTenantSourceVideo;
use App\Services\Social\FulfillDirectorAssetRequests;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

final class AnalyzeTenantSourceVideoJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;
    public int $timeout = 300;

    public function __construct(
        public readonly int $tenantId,
        public readonly int $assetId,
    ) {}

    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('tenant-source-video-'.$this->assetId))
                ->expireAfter(360),
        ];
    }

    public function handle(
        AnalyzeTenantSourceVideo $analyzer,
        FulfillDirectorAssetRequests $assetRequests,
    ): void
    {
        if (config('social.openai.reels.intelligence_enabled') !== true) {
            return;
        }

        $asset = SocialSourceAsset::query()
            ->with('tenant.settings')
            ->where('tenant_id', $this->tenantId)
            ->where('status', 'active')
            ->where('ai_enabled', true)
            ->where('asset_type', 'video')
            ->whereKey($this->assetId)
            ->first();

        if (! $asset
            || ($asset->tenant?->settings
                && ! $asset->tenant->settings->agentEnabled('reel_intelligence'))) {
            return;
        }

        $metadata = is_array($asset->metadata) ? $asset->metadata : [];
        $profile = is_array($metadata['video_profile'] ?? null)
            ? $metadata['video_profile']
            : null;

        if (is_array($profile)
            && (int) ($profile['profile_version'] ?? 1) >= AnalyzeTenantSourceVideo::PROFILE_VERSION) {
            $assetRequests->evaluateAsset($asset);

            return;
        }

        $analyzer->analyze($asset);

        $asset->refresh();
        $metadata = is_array($asset->metadata) ? $asset->metadata : [];
        unset($metadata['video_analysis_error']);
        $asset->forceFill(['metadata' => $metadata])->save();

        $assetRequests->evaluateAsset($asset);
    }

    public function failed(?\Throwable $exception): void
    {
        $asset = SocialSourceAsset::query()
            ->where('tenant_id', $this->tenantId)
            ->whereKey($this->assetId)
            ->first();

        if (! $asset) {
            return;
        }

        $message = mb_substr(
            $exception?->getMessage() ?? 'Source-video analysis failed.',
            0,
            1200,
        );
        $creditExhausted = str_contains($message, 'credit_balance_exhausted')
            || str_contains($message, 'insufficient_quota')
            || str_contains($message, 'no credits remaining');

        $metadata = is_array($asset->metadata) ? $asset->metadata : [];
        $metadata['video_analysis_error'] = [
            'code' => $creditExhausted ? 'openai_credits_exhausted' : 'analysis_failed',
            'message' => $creditExhausted
                ? 'OpenAI API credits are exhausted. Add API credits so Reel source analysis can complete.'
                : $message,
            'failed_at' => now()->toIso8601String(),
        ];

        $asset->forceFill(['metadata' => $metadata])->save();
    }
}
