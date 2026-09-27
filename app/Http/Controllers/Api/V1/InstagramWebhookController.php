<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessInstagramInboundEventJob;
use App\Models\SocialConnection;
use App\Models\SocialInboundEvent;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Throwable;

final class InstagramWebhookController extends Controller
{
    public function verify(Request $request): Response
    {
        $configured = config('social.instagram.webhook_verify_token');

        if (! is_string($configured) || trim($configured) === '') {
            return response('Instagram webhook verify token is not configured.', 503);
        }

        $mode = $request->query('hub.mode') ?? $request->query('hub_mode');
        $token = $request->query('hub.verify_token') ?? $request->query('hub_verify_token');
        $challenge = $request->query('hub.challenge') ?? $request->query('hub_challenge');

        if ($mode !== 'subscribe'
            || ! is_string($token)
            || ! hash_equals($configured, $token)
            || ! is_scalar($challenge)) {
            return response('Forbidden', 403);
        }

        return response((string) $challenge, 200, ['Content-Type' => 'text/plain']);
    }

    public function receive(Request $request): JsonResponse
    {
        $raw = $request->getContent();

        if (! $this->validSignature($raw, (string) $request->header('X-Hub-Signature-256', ''))) {
            return response()->json(['message' => 'Invalid webhook signature.'], 401);
        }

        try {
            $payload = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return response()->json(['message' => 'Invalid JSON.'], 400);
        }

        if (! is_array($payload) || ($payload['object'] ?? null) !== 'instagram') {
            return response()->json(['received' => true, 'accepted' => 0]);
        }

        $accepted = 0;

        foreach ($payload['entry'] ?? [] as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $connection = $this->connectionForEntry($entry);
            if (! $connection) {
                continue;
            }

            // Always persist matched inbound Instagram events first. The queued
            // processor decides whether Conversation Intelligence is enabled.
            // This prevents comments/DMs from being permanently lost while an
            // AI agent is temporarily disabled.
            $connection->forceFill(['last_webhook_at' => now()])->save();

            foreach ($this->commentEvents($entry) as $event) {
                if ($this->store($connection, $event)) {
                    $accepted++;
                }
            }

            foreach ($this->messageEvents($entry) as $event) {
                if ($this->store($connection, $event)) {
                    $accepted++;
                }
            }
        }

        return response()->json([
            'received' => true,
            'accepted' => $accepted,
        ]);
    }

    private function validSignature(string $raw, string $signature): bool
    {
        $secret = config('social.instagram.client_secret');

        if (! is_string($secret) || trim($secret) === '' || $signature === '') {
            return false;
        }

        $expected = 'sha256='.hash_hmac('sha256', $raw, $secret);

        return hash_equals($expected, $signature);
    }

    private function connectionForEntry(array $entry): ?SocialConnection
    {
        $ids = [];

        if (isset($entry['id']) && is_scalar($entry['id'])) {
            $ids[] = (string) $entry['id'];
        }

        foreach ($entry['messaging'] ?? [] as $message) {
            if (! is_array($message)) {
                continue;
            }

            foreach (['recipient', 'sender'] as $side) {
                $id = data_get($message, $side.'.id');
                if (is_scalar($id)) {
                    $ids[] = (string) $id;
                }
            }
        }

        $ids = array_values(array_unique(array_filter($ids)));

        if ($ids === []) {
            return null;
        }

        return SocialConnection::query()
            ->with(['tenant.settings'])
            ->where('platform', 'instagram')
            ->where('status', 'active')
            ->whereIn('account_id', $ids)
            ->latest('id')
            ->first();
    }

    /** @return list<array<string,mixed>> */
    private function commentEvents(array $entry): array
    {
        $events = [];

        foreach ($entry['changes'] ?? [] as $change) {
            if (! is_array($change)
                || ! in_array($change['field'] ?? null, ['comments', 'live_comments'], true)) {
                continue;
            }

            $value = is_array($change['value'] ?? null) ? $change['value'] : [];
            $externalId = $this->string($value['id'] ?? $value['comment_id'] ?? null);
            $text = $this->string($value['text'] ?? null);

            if ($externalId === null) {
                $externalId = hash('sha256', json_encode($change, JSON_UNESCAPED_UNICODE));
            }

            $events[] = [
                'source_kind' => 'comment',
                'external_event_id' => $externalId,
                'external_media_id' => $this->string(data_get($value, 'media.id')),
                'sender_external_id' => $this->string(data_get($value, 'from.id')),
                'sender_username' => $this->string(data_get($value, 'from.username')),
                'body' => $text,
                'message_type' => 'text',
                'received_at' => $this->date(
                    $value['timestamp'] ?? $entry['time'] ?? null,
                ),
                'context' => [
                    'webhook_field' => (string) ($change['field'] ?? 'comments'),
                ],
            ];
        }

        return $events;
    }

    /** @return list<array<string,mixed>> */
    private function messageEvents(array $entry): array
    {
        $events = [];

        foreach ($entry['messaging'] ?? [] as $messageEvent) {
            if (! is_array($messageEvent)
                || (bool) data_get($messageEvent, 'message.is_echo', false)) {
                continue;
            }

            $message = is_array($messageEvent['message'] ?? null)
                ? $messageEvent['message']
                : [];
            $externalId = $this->string($message['mid'] ?? null);

            if ($externalId === null) {
                $externalId = hash(
                    'sha256',
                    json_encode($messageEvent, JSON_UNESCAPED_UNICODE),
                );
            }

            $text = $this->string($message['text'] ?? null);
            $attachments = is_array($message['attachments'] ?? null)
                ? $message['attachments']
                : [];
            $attachmentTypes = collect($attachments)
                ->map(static fn ($attachment): ?string =>
                    is_array($attachment) && is_string($attachment['type'] ?? null)
                        ? $attachment['type']
                        : null
                )
                ->filter()
                ->unique()
                ->values()
                ->all();

            $events[] = [
                'source_kind' => 'dm',
                'external_event_id' => $externalId,
                'external_media_id' => null,
                'sender_external_id' => $this->string(data_get($messageEvent, 'sender.id')),
                'sender_username' => null,
                'body' => $text,
                'message_type' => $text !== null
                    ? 'text'
                    : ($attachmentTypes !== [] ? 'attachment' : 'other'),
                'received_at' => $this->date($messageEvent['timestamp'] ?? $entry['time'] ?? null),
                'context' => [
                    'attachment_types' => $attachmentTypes,
                    'has_referral' => is_array($messageEvent['referral'] ?? null),
                    'instagram_sales_label' =>
                        $this->nativeSalesLabel($messageEvent, $entry),
                ],
            ];
        }

        return $events;
    }

    /** @param array<string,mixed> $event */
    private function store(SocialConnection $connection, array $event): bool
    {
        $senderId = $this->string($event['sender_external_id'] ?? null);
        if ($senderId !== null && $senderId === (string) $connection->account_id) {
            return false;
        }

        $sourceHash = hash_hmac(
            'sha256',
            $connection->id.'|'.$event['source_kind'].'|'.$event['external_event_id'],
            (string) config('app.key'),
        );

        $existing = SocialInboundEvent::query()
            ->where('source_hash', $sourceHash)
            ->first();

        if ($existing) {
            return false;
        }

        $scope = $event['source_kind'] === 'dm'
            ? 'instagram_business_manage_messages'
            : 'instagram_business_manage_comments';

        $row = SocialInboundEvent::query()->create([
            'tenant_id' => $connection->tenant_id,
            'social_connection_id' => $connection->id,
            'platform' => 'instagram',
            'source_kind' => $event['source_kind'],
            'source_hash' => $sourceHash,
            'external_event_id' => $event['external_event_id'],
            'external_media_id' => $event['external_media_id'],
            'sender_external_id' => $senderId,
            'sender_username' => $event['sender_username'],
            'body' => $event['body'],
            'message_type' => $event['message_type'],
            'context' => $event['context'],
            'reply_eligible' => in_array($scope, $connection->scopes ?? [], true),
            'processing_status' => 'queued',
            'received_at' => $event['received_at'],
        ]);

        ProcessInstagramInboundEventJob::dispatch(
            (int) $connection->tenant_id,
            (int) $row->id,
        );

        return true;
    }

    private function nativeSalesLabel(
        array $messageEvent,
        array $entry,
    ): ?string {
        foreach ([
            data_get($messageEvent, 'sales_label'),
            data_get($messageEvent, 'conversation_label'),
            data_get($messageEvent, 'lead_status'),
            data_get($messageEvent, 'order_status'),
            data_get($entry, 'sales_label'),
            data_get($entry, 'conversation_label'),
        ] as $value) {
            if (is_scalar($value) && trim((string) $value) !== '') {
                return mb_substr(trim((string) $value), 0, 128);
            }
        }

        return null;
    }

    private function date(mixed $value): CarbonImmutable
    {
        try {
            if (is_numeric($value)) {
                $number = (int) $value;

                return $number > 100000000000
                    ? CarbonImmutable::createFromTimestampMs($number)
                    : CarbonImmutable::createFromTimestamp($number);
            }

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
}
