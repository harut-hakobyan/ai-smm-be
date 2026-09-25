<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialAudienceSignal;
use App\Models\SocialMediaItem;
use App\Models\Tenant;
use Throwable;

final class RefreshTenantAudienceIntelligence
{
    public function __construct(
        private readonly ClassifyTenantAudienceSignal $classifier,
    ) {}

    /** @return array{classified:int,failed:int,skipped:int} */
    public function refresh(Tenant $tenant, int $limit = 8): array
    {
        $settings = $tenant->settings()->first();

        if (($settings?->audience_intelligence_enabled ?? true) !== true) {
            return ['classified' => 0, 'failed' => 0, 'skipped' => 0];
        }

        $alreadyClassified = SocialAudienceSignal::query()
            ->where('tenant_id', $tenant->id)
            ->pluck('social_media_item_id');

        $media = SocialMediaItem::query()
            ->where('tenant_id', $tenant->id)
            ->where('platform', 'instagram')
            ->whereNotNull('caption')
            ->where('caption', '!=', '')
            ->whereNotIn('id', $alreadyClassified)
            ->latest('published_at')
            ->limit(max(1, min(30, $limit)))
            ->get();

        $classified = 0;
        $failed = 0;
        $skipped = 0;

        foreach ($media as $item) {
            try {
                $this->classifier->classify($tenant, $item);
                $classified++;
            } catch (Throwable $exception) {
                report($exception);
                $failed++;
            }
        }

        if ($media->isEmpty()) {
            $skipped = 1;
        }

        return compact('classified', 'failed', 'skipped');
    }
}
