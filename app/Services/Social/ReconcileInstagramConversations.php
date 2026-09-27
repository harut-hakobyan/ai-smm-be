<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Jobs\ProcessInstagramInboundEventJob;
use App\Models\SocialConnection;
use App\Models\SocialInboundEvent;
use App\Models\SocialMediaItem;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

final class ReconcileInstagramConversations
{
    /**
     * @return array{
     *   comments_fetched:int,
     *   dms_fetched:int,
     *   created:int,
     *   duplicates:int,
     *   comment_errors:int,
     *   dm_errors:int
     * }
     */
    public function reconcile(SocialConnection $connection, int $limit = 100): array
    {
        if ($connection->platform !== 'instagram' || $connection->status !== 'active') {
            throw new RuntimeException('Instagram connection is not active.');
        }

        $connection->loadMissing('tenant.settings');

        if ($connection->tenant?->settings?->conversation_intelligence_enabled !== true) {
            return $this->result();
        }

        $token = (string) $connection->access_token;
        if ($token === '') {
            throw new RuntimeException('Instagram access token is missing.');
        }

        if ($connection->token_expires_at && $connection->token_expires_at->isPast()) {
            throw new RuntimeException('Instagram access token has expired.');
        }

        $limit = max(1, min(250, $limit));
        $commentsScope = in_array(
            'instagram_business_manage_comments',
            $connection->scopes ?? [],
            true,
        );
        $messagesScope = in_array(
            'instagram_business_manage_messages',
            $connection->scopes ?? [],
            true,
        );

        $result = $this->result();

        if ($commentsScope) {
            $this->reconcileComments($connection, $token, $limit, $result);
        }

        if ($messagesScope && $result['created'] < $limit) {
            $this->reconcileDms(
                $connection,
                $token,
                $limit - $result['created'],
                $result,
            );
        }

        return $result;
    }

    /** @param array<string,int> $result */
    private function reconcileComments(
        SocialConnection $connection,
        string $token,
        int $limit,
        array &$result,
    ): void {
        $media = SocialMediaItem::query()
            ->where('tenant_id', $connection->tenant_id)
            ->where('social_connection_id', $connection->id)
            ->where('platform', 'instagram')
            ->whereNotNull('external_id')
            ->latest('published_at')
            ->limit(25)
            ->get(['external_id']);

        foreach ($media as $item) {
            if ($result['created'] >= $limit) {
                break;
            }

            try {
                $response = $this->http($token)->get(
                    $this->graphUrl($item->external_id.'/comments'),
                    [
                        'fields' => 'id,text,timestamp,from{id,username}',
                        'limit' => min(50, $limit - $result['created'] + 10),
                    ],
                );

                if (! $response->successful()) {
                    $result['comment_errors']++;
                    continue;
                }

                foreach ($response->json('data', []) as $comment) {
                    if (! is_array($comment)) {
                        continue;
                    }

                    $externalId = $this->string($comment['id'] ?? null);
                    if ($externalId === null) {
                        continue;
                    }

                    $result['comments_fetched']++;

                    $created = $this->store(
                        $connection,
                        'comment',
                        $externalId,
                        $this->string($item->external_id),
                        $this->string(data_get($comment, 'from.id')),
                        $this->string(data_get($comment, 'from.username')),
                        $this->string($comment['text'] ?? null),
                        'text',
                        $this->date($comment['timestamp'] ?? null),
                        ['ingestion_source' => 'reconciliation'],
                    );

                    $result[$created ? 'created' : 'duplicates']++;

                    if ($result['created'] >= $limit) {
                        break 2;
                    }
                }
            } catch (Throwable) {
                $result['comment_errors']++;
            }
        }
    }

    /** @param array<string,int> $result */
    private function reconcileDms(
        SocialConnection $connection,
        string $token,
        int $limit,
        array &$result,
    ): void {
        if ($limit <= 0) {
            return;
        }

        try {
            $response = $this->http($token)->get(
                $this->graphUrl($connection->account_id.'/conversations'),
                [
                    'platform' => 'instagram',
                    'fields' => 'id,updated_time,messages.limit(20){id,message,from,to,created_time}',
                    'limit' => 25,
                ],
            );

            if (! $response->successful()) {
                $result['dm_errors']++;
                return;
            }

            foreach ($response->json('data', []) as $conversation) {
                if (! is_array($conversation)) {
                    continue;
                }

                foreach (data_get($conversation, 'messages.data', []) as $message) {
                    if (! is_array($message)) {
                        continue;
                    }

                    $externalId = $this->string($message['id'] ?? null);
                    $fromId = $this->string(data_get($message, 'from.id'));
                    if ($externalId === null || $fromId === null) {
                        continue;
                    }

                    if ($fromId === (string) $connection->account_id) {
                        continue;
                    }

                    $body = $this->string($message['message'] ?? null);
                    if ($body === null) {
                        continue;
                    }

                    $result['dms_fetched']++;

                    $created = $this->store(
                        $connection,
                        'dm',
                        $externalId,
                        null,
                        $fromId,
                        null,
                        $body,
                        'text',
                        $this->date($message['created_time'] ?? null),
                        [
                            'ingestion_source' => 'reconciliation',
                            'conversation_id' => $this->string($conversation['id'] ?? null),
                            'instagram_sales_label' =>
                                $this->nativeSalesLabel($conversation),
                        ],
                    );

                    $result[$created ? 'created' : 'duplicates']++;

                    if ($result['created'] >= $limit) {
                        return;
                    }
                }
            }
        } catch (Throwable) {
            $result['dm_errors']++;
        }
    }

    /**
     * @param array<string,mixed> $context
     */
    private function store(
        SocialConnection $connection,
        string $kind,
        string $externalId,
        ?string $mediaId,
        ?string $senderId,
        ?string $senderUsername,
        ?string $body,
        string $messageType,
        CarbonImmutable $receivedAt,
        array $context,
    ): bool {
        if ($senderId !== null && $senderId === (string) $connection->account_id) {
            return false;
        }

        $sourceHash = hash_hmac(
            'sha256',
            $connection->id.'|'.$kind.'|'.$externalId,
            (string) config('app.key'),
        );

        if (SocialInboundEvent::query()->where('source_hash', $sourceHash)->exists()) {
            return false;
        }

        $scope = $kind === 'dm'
            ? 'instagram_business_manage_messages'
            : 'instagram_business_manage_comments';

        try {
            $row = SocialInboundEvent::query()->create([
                'tenant_id' => $connection->tenant_id,
                'social_connection_id' => $connection->id,
                'platform' => 'instagram',
                'source_kind' => $kind,
                'source_hash' => $sourceHash,
                'external_event_id' => $externalId,
                'external_media_id' => $mediaId,
                'sender_external_id' => $senderId,
                'sender_username' => $senderUsername,
                'body' => $body,
                'message_type' => $messageType,
                'context' => $context,
                'reply_eligible' => in_array($scope, $connection->scopes ?? [], true),
                'processing_status' => 'queued',
                'received_at' => $receivedAt,
            ]);
        } catch (QueryException $exception) {
            if (SocialInboundEvent::query()->where('source_hash', $sourceHash)->exists()) {
                return false;
            }

            throw $exception;
        }

        ProcessInstagramInboundEventJob::dispatch(
            (int) $connection->tenant_id,
            (int) $row->id,
        );

        return true;
    }

    private function nativeSalesLabel(array $conversation): ?string
    {
        foreach ([
            $conversation['sales_label'] ?? null,
            $conversation['conversation_label'] ?? null,
            $conversation['lead_status'] ?? null,
            $conversation['order_status'] ?? null,
        ] as $value) {
            if (is_scalar($value) && trim((string) $value) !== '') {
                return mb_substr(trim((string) $value), 0, 128);
            }
        }

        return null;
    }

    private function graphUrl(string $path): string
    {
        $base = rtrim(
            (string) config('social.instagram.graph_base_url', 'https://graph.instagram.com'),
            '/',
        );
        $version = trim((string) config('social.instagram.graph_version', ''));

        return $base.'/'.($version !== '' ? trim($version, '/').'/' : '').ltrim($path, '/');
    }

    private function http(string $token): PendingRequest
    {
        return Http::withToken($token)
            ->acceptJson()
            ->connectTimeout(10)
            ->timeout(30)
            ->retry(1, 500, throw: false);
    }

    private function date(mixed $value): CarbonImmutable
    {
        try {
            if (is_string($value) && trim($value) !== '') {
                return CarbonImmutable::parse($value);
            }
        } catch (Throwable) {
            // Fall through.
        }

        return CarbonImmutable::now();
    }

    private function string(mixed $value): ?string
    {
        return is_scalar($value) && trim((string) $value) !== ''
            ? trim((string) $value)
            : null;
    }

    /** @return array<string,int> */
    private function result(): array
    {
        return [
            'comments_fetched' => 0,
            'dms_fetched' => 0,
            'created' => 0,
            'duplicates' => 0,
            'comment_errors' => 0,
            'dm_errors' => 0,
        ];
    }
}
