<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialInboundEvent;
use App\Models\SocialReplySend;
use App\Models\SocialReplySendEvent;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

final class SendInstagramReply
{
    public function send(
        Tenant $tenant,
        SocialInboundEvent $event,
        User $user,
        string $body,
    ): SocialReplySend {
        abort_unless((bool) config('social.reply_send_enabled'), 409, 'Human reply sending is globally disabled.');

        $settings = $tenant->settings()->first();
        abort_unless(
            $settings?->reply_sending_enabled === true,
            409,
            'Human reply sending is disabled for this workspace.',
        );

        abort_unless((int) $event->tenant_id === (int) $tenant->id, 404);

        $event->loadMissing(['connection', 'replyDraft']);
        $connection = $event->connection;
        $draft = $event->replyDraft;

        abort_unless($event->reply_eligible === true, 422, 'This inbound event is not eligible for API replies.');
        abort_unless($connection && $connection->status === 'active', 409, 'Instagram connection is not active.');
        abort_unless((int) $connection->tenant_id === (int) $tenant->id, 404);
        abort_unless($draft && $draft->status !== 'no_reply', 422, 'This event has no approved reply draft to review.');

        $body = trim($body);
        abort_unless($body !== '', 422, 'Reply body is required.');
        abort_unless(mb_strlen($body) <= 1000, 422, 'Reply body must not exceed 1000 characters.');

        if ($connection->token_expires_at && $connection->token_expires_at->isPast()) {
            abort(409, 'Instagram access token has expired.');
        }

        $requiredScope = $event->source_kind === 'dm'
            ? 'instagram_business_manage_messages'
            : 'instagram_business_manage_comments';

        abort_unless(
            in_array($requiredScope, $connection->scopes ?? [], true),
            409,
            'Instagram connection is missing the required permission.',
        );

        if ($event->source_kind === 'dm') {
            abort_unless(
                is_string($event->sender_external_id) && trim($event->sender_external_id) !== '',
                422,
                'Instagram sender id is missing for this DM.',
            );
        } elseif ($event->source_kind === 'comment') {
            abort_unless(
                is_string($event->external_event_id) && trim($event->external_event_id) !== '',
                422,
                'Instagram comment id is missing.',
            );
        } else {
            abort(422, 'Unsupported inbound event type.');
        }

        try {
            SocialReplySend::query()->firstOrCreate(
                ['social_inbound_event_id' => $event->id],
                [
                    'tenant_id' => $tenant->id,
                    'social_reply_draft_id' => $draft->id,
                    'social_connection_id' => $connection->id,
                    'approved_by_user_id' => $user->id,
                    'channel' => $event->source_kind === 'dm' ? 'private_dm' : 'public_comment',
                    'status' => 'pending',
                    'body_snapshot' => $body,
                    'attempt_count' => 0,
                ],
            );
        } catch (QueryException) {
            // A concurrent request may have won the unique inbound-event insert.
        }

        $send = DB::transaction(function () use (
            $event,
            $tenant,
            $draft,
            $connection,
            $user,
            $body,
        ): SocialReplySend {
            $send = SocialReplySend::query()
                ->where('social_inbound_event_id', $event->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($send->status === 'sent') {
                return $send;
            }

            abort_if(
                in_array($send->status, ['sending', 'uncertain'], true),
                409,
                $send->status === 'uncertain'
                    ? 'The previous send result is uncertain. Check Instagram before trying again.'
                    : 'This reply is already being sent.',
            );

            $send->fill([
                'tenant_id' => $tenant->id,
                'social_reply_draft_id' => $draft->id,
                'social_connection_id' => $connection->id,
                'approved_by_user_id' => $user->id,
                'channel' => $event->source_kind === 'dm' ? 'private_dm' : 'public_comment',
                'status' => 'sending',
                'body_snapshot' => $body,
                'attempt_count' => (int) $send->attempt_count + 1,
                'external_reply_id' => null,
                'last_error' => null,
                'sent_at' => null,
            ])->save();

            return $send;
        });

        if ($send->status === 'sent') {
            return $send->refresh();
        }

        $this->event($send, $user, 'send_started', null, 'Human-approved reply send started.');

        try {
            $response = $event->source_kind === 'dm'
                ? $this->sendDm($event, $body)
                : $this->sendComment($event, $body);
        } catch (ConnectionException $exception) {
            $send->forceFill([
                'status' => 'uncertain',
                'last_error' => 'Network failure after send attempt. Check Instagram before retrying.',
            ])->save();

            $this->event(
                $send,
                $user,
                'send_uncertain',
                null,
                mb_substr($exception->getMessage(), 0, 500),
            );

            return $send->refresh();
        } catch (Throwable $exception) {
            $send->forceFill([
                'status' => 'failed',
                'last_error' => mb_substr($exception->getMessage(), 0, 1200),
            ])->save();

            $this->event(
                $send,
                $user,
                'send_failed',
                null,
                mb_substr($exception->getMessage(), 0, 500),
            );

            return $send->refresh();
        }

        if (! $response->successful()) {
            $message = $this->responseMessage($response);

            $send->forceFill([
                'status' => $response->serverError() ? 'uncertain' : 'failed',
                'last_error' => $message,
            ])->save();

            $this->event(
                $send,
                $user,
                $response->serverError() ? 'send_uncertain' : 'send_failed',
                $response->status(),
                $message,
            );

            return $send->refresh();
        }

        $externalId = $event->source_kind === 'dm'
            ? $response->json('message_id')
            : $response->json('id');

        $send->forceFill([
            'status' => 'sent',
            'external_reply_id' => is_scalar($externalId) ? (string) $externalId : null,
            'last_error' => null,
            'sent_at' => now(),
        ])->save();

        $this->event(
            $send,
            $user,
            'sent',
            $response->status(),
            'Instagram reply sent successfully.',
            ['external_reply_id' => $send->external_reply_id],
        );

        return $send->refresh();
    }

    private function sendDm(SocialInboundEvent $event, string $body): Response
    {
        $connection = $event->connection;

        return $this->http($connection->access_token)
            ->post(
                $this->graphUrl($connection->account_id.'/messages'),
                [
                    'recipient' => ['id' => $event->sender_external_id],
                    'message' => ['text' => $body],
                ],
            );
    }

    private function sendComment(SocialInboundEvent $event, string $body): Response
    {
        return $this->http($event->connection->access_token)
            ->asForm()
            ->post(
                $this->graphUrl($event->external_event_id.'/replies'),
                ['message' => $body],
            );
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

    private function http(string $accessToken): PendingRequest
    {
        return \Illuminate\Support\Facades\Http::withToken($accessToken)
            ->acceptJson()
            ->connectTimeout(10)
            ->timeout(35);
    }

    private function responseMessage(Response $response): string
    {
        $parts = array_values(array_filter([
            $response->json('error.code'),
            $response->json('error.error_subcode'),
            is_string($response->json('error.message'))
                ? mb_substr((string) $response->json('error.message'), 0, 500)
                : null,
        ], static fn ($value): bool => is_string($value) || is_int($value)));

        return 'HTTP '.$response->status().
            ($parts !== [] ? ' / '.implode(' / ', array_map('strval', $parts)) : '');
    }

    /** @param array<string,mixed> $metadata */
    private function event(
        SocialReplySend $send,
        User $user,
        string $event,
        ?int $httpStatus,
        ?string $message,
        array $metadata = [],
    ): SocialReplySendEvent {
        return SocialReplySendEvent::query()->create([
            'tenant_id' => $send->tenant_id,
            'social_reply_send_id' => $send->id,
            'user_id' => $user->id,
            'event' => $event,
            'status' => $send->status,
            'http_status' => $httpStatus,
            'message' => $message ? mb_substr($message, 0, 1200) : null,
            'metadata' => $metadata,
        ]);
    }
}
