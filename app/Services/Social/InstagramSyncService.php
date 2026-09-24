<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialConnection;
use App\Models\SocialMediaItem;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

final class InstagramSyncService
{
    /**
     * @return array{profile:array<string,mixed>,synced_media:int}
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

        try {
            $profileResponse = $this->http()->get('https://graph.instagram.com/me', [
                'fields' => 'id,username,account_type',
                'access_token' => $accessToken,
            ]);

            if (! $profileResponse->successful()) {
                throw new RuntimeException('Instagram profile sync failed (HTTP '.$profileResponse->status().').');
            }

            /** @var array<string,mixed> $profile */
            $profile = $profileResponse->json() ?? [];

            $mediaResponse = $this->http()->get('https://graph.instagram.com/me/media', [
                'fields' => 'id,caption,media_type,media_url,permalink,thumbnail_url,timestamp,username',
                'limit' => 50,
                'access_token' => $accessToken,
            ]);

            if (! $mediaResponse->successful()) {
                throw new RuntimeException('Instagram media sync failed (HTTP '.$mediaResponse->status().').');
            }

            $items = $mediaResponse->json('data', []);
            if (! is_array($items)) {
                $items = [];
            }

            $synced = 0;

            foreach ($items as $item) {
                if (! is_array($item) || empty($item['id'])) {
                    continue;
                }

                SocialMediaItem::query()->updateOrCreate(
                    [
                        'social_connection_id' => $connection->id,
                        'external_id' => (string) $item['id'],
                    ],
                    [
                        'tenant_id' => $connection->tenant_id,
                        'platform' => 'instagram',
                        'media_type' => isset($item['media_type']) ? (string) $item['media_type'] : null,
                        'caption' => isset($item['caption']) ? (string) $item['caption'] : null,
                        'media_url' => isset($item['media_url']) ? (string) $item['media_url'] : null,
                        'thumbnail_url' => isset($item['thumbnail_url']) ? (string) $item['thumbnail_url'] : null,
                        'permalink' => isset($item['permalink']) ? (string) $item['permalink'] : null,
                        'published_at' => ! empty($item['timestamp']) ? Carbon::parse((string) $item['timestamp']) : null,
                        'raw_payload' => $item,
                    ],
                );

                $synced++;
            }

            $connection->forceFill([
                'username' => $profile['username'] ?? $connection->username,
                'profile_data' => $profile,
                'last_synced_at' => now(),
                'sync_error' => null,
            ])->save();

            return [
                'profile' => $profile,
                'synced_media' => $synced,
            ];
        } catch (Throwable $exception) {
            $message = $exception instanceof RuntimeException
                ? $exception->getMessage()
                : 'Instagram sync failed unexpectedly.';

            $connection->forceFill(['sync_error' => $message])->save();

            throw new RuntimeException($message, previous: $exception);
        }
    }

    private function http(): PendingRequest
    {
        return Http::acceptJson()
            ->timeout(30)
            ->retry(2, 500, throw: false);
    }
}
