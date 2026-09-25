<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialConnection;
use App\Models\SocialMediaInsightSnapshot;
use App\Models\SocialMediaItem;
use App\Models\SocialPublication;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

final class InstagramSyncService
{
    private const COMMON_INSIGHT_METRICS = [
        'views',
        'reach',
        'likes',
        'comments',
        'saved',
        'shares',
        'total_interactions',
    ];

    private const REEL_INSIGHT_METRICS = [
        'ig_reels_avg_watch_time',
        'ig_reels_video_view_total_time',
    ];

    /**
     * @return array{
     *   profile:array<string,mixed>,
     *   synced_media:int,
     *   synced_insights:int,
     *   insight_warnings:int,
     *   insights_available:bool,
     *   insights_skipped_missing_scope:int
     * }
     */
    public function sync(SocialConnection $connection): array
    {
        if ($connection->platform !== 'instagram' || $connection->status !== 'active') {
            throw new RuntimeException('Instagram connection is not active.');
        }

        $accessToken = (string) $connection->access_token;
        if ($accessToken === '') {
            throw new RuntimeException('Instagram access token is missing.');
        }

        $insightsScopeGranted = in_array(
            'instagram_business_manage_insights',
            $connection->scopes ?? [],
            true,
        );

        try {
            $profile = $this->fetchProfile($accessToken);
            $items = $this->fetchRecentMedia($accessToken);

            $syncedMedia = 0;
            $syncedInsights = 0;
            $insightWarnings = 0;
            $insightsSkippedMissingScope = 0;

            foreach ($items as $item) {
                if (! is_array($item) || empty($item['id'])) {
                    continue;
                }

                $media = SocialMediaItem::query()->updateOrCreate(
                    [
                        'social_connection_id' => $connection->id,
                        'external_id' => (string) $item['id'],
                    ],
                    [
                        'tenant_id' => $connection->tenant_id,
                        'platform' => 'instagram',
                        'media_type' => isset($item['media_type']) ? (string) $item['media_type'] : null,
                        'media_product_type' => isset($item['media_product_type'])
                            ? (string) $item['media_product_type']
                            : null,
                        'caption' => isset($item['caption']) ? (string) $item['caption'] : null,
                        'media_url' => isset($item['media_url']) ? (string) $item['media_url'] : null,
                        'thumbnail_url' => isset($item['thumbnail_url']) ? (string) $item['thumbnail_url'] : null,
                        'permalink' => isset($item['permalink']) ? (string) $item['permalink'] : null,
                        'published_at' => ! empty($item['timestamp'])
                            ? Carbon::parse((string) $item['timestamp'])
                                ->setTimezone((string) config('app.timezone', 'UTC'))
                            : null,
                        'like_count' => isset($item['like_count']) ? (int) $item['like_count'] : null,
                        'comments_count' => isset($item['comments_count']) ? (int) $item['comments_count'] : null,
                        'raw_payload' => $item,
                    ],
                );

                SocialPublication::query()
                    ->where('tenant_id', $connection->tenant_id)
                    ->where('social_connection_id', $connection->id)
                    ->where('instagram_media_id', $media->external_id)
                    ->where(function ($query) use ($media): void {
                        $query
                            ->whereNull('social_media_item_id')
                            ->orWhere(
                                'social_media_item_id',
                                '!=',
                                $media->id,
                            );
                    })
                    ->update([
                        'social_media_item_id' => $media->id,
                    ]);

                $syncedMedia++;

                try {
                    if ($this->shouldRefreshInsights($media)) {
                        if (! $insightsScopeGranted) {
                            $insightsSkippedMissingScope++;
                            continue;
                        }

                        if ($this->syncMediaInsights($connection, $media, $accessToken)) {
                            $syncedInsights++;
                        }
                    }
                } catch (Throwable $exception) {
                    report($exception);
                    $insightWarnings++;
                }
            }

            $existingProfileData = is_array($connection->profile_data)
                ? $connection->profile_data
                : [];

            $connection->forceFill([
                'username' => $profile['username'] ?? $connection->username,
                'profile_data' => [
                    ...$existingProfileData,
                    ...$profile,
                ],
                'last_synced_at' => now(),
                'sync_error' => null,
            ])->save();

            return [
                'profile' => $profile,
                'synced_media' => $syncedMedia,
                'synced_insights' => $syncedInsights,
                'insight_warnings' => $insightWarnings,
                'insights_available' => $insightsScopeGranted,
                'insights_skipped_missing_scope' => $insightsSkippedMissingScope,
            ];
        } catch (Throwable $exception) {
            $message = $exception instanceof RuntimeException
                ? $exception->getMessage()
                : 'Instagram sync failed unexpectedly.';

            $connection->forceFill(['sync_error' => $message])->save();

            throw new RuntimeException($message, previous: $exception);
        }
    }

    /**
     * @return array<string,mixed>
     */
    private function fetchProfile(string $accessToken): array
    {
        $response = $this->http()->get('https://graph.instagram.com/me', [
            'fields' => 'id,username,account_type',
            'access_token' => $accessToken,
        ]);

        if (! $response->successful()) {
            throw new RuntimeException('Instagram profile sync failed (HTTP '.$response->status().').');
        }

        $profile = $response->json();

        return is_array($profile) ? $profile : [];
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function fetchRecentMedia(string $accessToken): array
    {
        $response = $this->http()->get('https://graph.instagram.com/me/media', [
            'fields' => implode(',', [
                'id',
                'caption',
                'media_type',
                'media_product_type',
                'media_url',
                'permalink',
                'thumbnail_url',
                'timestamp',
                'username',
                'like_count',
                'comments_count',
            ]),
            'limit' => 50,
            'access_token' => $accessToken,
        ]);

        if (! $response->successful()) {
            throw new RuntimeException('Instagram media sync failed (HTTP '.$response->status().').');
        }

        $items = $response->json('data', []);

        return is_array($items) ? $items : [];
    }

    private function syncMediaInsights(
        SocialConnection $connection,
        SocialMediaItem $media,
        string $accessToken,
    ): bool {
        $metrics = self::COMMON_INSIGHT_METRICS;

        if (strtoupper((string) $media->media_product_type) === 'REELS') {
            $metrics = [...$metrics, ...self::REEL_INSIGHT_METRICS];
        }

        $response = $this->insightsRequest($media->external_id, $metrics, $accessToken);

        if (! $response->successful() &&
            strtoupper((string) $media->media_product_type) === 'REELS') {
            $metrics = self::COMMON_INSIGHT_METRICS;
            $response = $this->insightsRequest($media->external_id, $metrics, $accessToken);
        }

        if (! $response->successful()) {
            throw new RuntimeException(
                'Instagram insights sync failed for media '.$media->external_id.
                ' (HTTP '.$response->status().').',
            );
        }

        $data = $response->json('data', []);
        if (! is_array($data)) {
            $data = [];
        }

        $values = $this->normalizeInsights($data);

        SocialMediaInsightSnapshot::query()->updateOrCreate(
            [
                'social_media_item_id' => $media->id,
                'snapshot_hour' => now()->startOfHour(),
            ],
            [
                'tenant_id' => $connection->tenant_id,
                'social_connection_id' => $connection->id,
                'views' => $this->metricValue($values, 'views'),
                'reach' => $this->metricValue($values, 'reach'),
                'likes' => $this->metricValue($values, 'likes', $media->like_count),
                'comments' => $this->metricValue($values, 'comments', $media->comments_count),
                'saved' => $this->metricValue($values, 'saved'),
                'shares' => $this->metricValue($values, 'shares'),
                'total_interactions' => $this->metricValue($values, 'total_interactions'),
                'avg_watch_time_ms' => $this->metricValue($values, 'ig_reels_avg_watch_time'),
                'total_watch_time_ms' => $this->metricValue(
                    $values,
                    'ig_reels_video_view_total_time',
                ),
                'raw_payload' => $data,
            ],
        );

        return true;
    }

    /**
     * @param array<int,mixed> $data
     * @return array<string,int|null>
     */
    private function normalizeInsights(array $data): array
    {
        $normalized = [];

        foreach ($data as $metric) {
            if (! is_array($metric) || empty($metric['name'])) {
                continue;
            }

            $name = (string) $metric['name'];
            $value = null;

            if (isset($metric['values'][0]['value']) && is_numeric($metric['values'][0]['value'])) {
                $value = (int) round((float) $metric['values'][0]['value']);
            } elseif (isset($metric['total_value']['value']) && is_numeric($metric['total_value']['value'])) {
                $value = (int) round((float) $metric['total_value']['value']);
            } elseif (isset($metric['value']) && is_numeric($metric['value'])) {
                $value = (int) round((float) $metric['value']);
            }

            $normalized[$name] = $value;
        }

        return $normalized;
    }

    /**
     * @param array<string,int|null> $metrics
     */
    private function metricValue(array $metrics, string $name, mixed $fallback = null): ?int
    {
        if (array_key_exists($name, $metrics) && $metrics[$name] !== null) {
            return $metrics[$name];
        }

        return is_numeric($fallback) ? (int) $fallback : null;
    }

    private function shouldRefreshInsights(SocialMediaItem $media): bool
    {
        $latestSnapshot = SocialMediaInsightSnapshot::query()
            ->where('social_media_item_id', $media->id)
            ->latest('snapshot_hour')
            ->first(['snapshot_hour']);

        if (! $latestSnapshot) {
            return true;
        }

        $publishedAt = $media->published_at;

        if (! $publishedAt || $publishedAt->greaterThanOrEqualTo(now()->subDays(2))) {
            return $latestSnapshot->snapshot_hour->lt(now()->startOfHour());
        }

        if ($publishedAt->greaterThanOrEqualTo(now()->subDays(30))) {
            return $latestSnapshot->snapshot_hour->lte(now()->subHours(6));
        }

        return $latestSnapshot->snapshot_hour->lt(now()->startOfDay());
    }

    /**
     * @param array<int,string> $metrics
     */
    private function insightsRequest(string $mediaId, array $metrics, string $accessToken)
    {
        return $this->http()->get(
            'https://graph.instagram.com/'.$mediaId.'/insights',
            [
                'metric' => implode(',', $metrics),
                'access_token' => $accessToken,
            ],
        );
    }

    private function http(): PendingRequest
    {
        return Http::acceptJson()
            ->timeout(30)
            ->retry(2, 500, throw: false);
    }
}
