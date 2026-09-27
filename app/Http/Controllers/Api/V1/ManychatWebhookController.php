<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessInstagramInboundEventJob;
use App\Models\SocialInboundEvent;
use App\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

final class ManychatWebhookController extends Controller
{
    public function receive(Request $request, Tenant $tenant): JsonResponse
    {
        $configuredSecret = trim((string) config('social.manychat.webhook_secret', ''));
        $providedSecret = trim((string) $request->header('X-AI-SMM-Webhook-Secret', ''));

        if ($configuredSecret === ''
            || $providedSecret === ''
            || ! hash_equals($configuredSecret, $providedSecret)) {
            return response()->json(['message' => 'Unauthorized.'], 401);
        }

        $allowedTenant = trim((string) config('social.manychat.tenant_slug', ''));
        if ($allowedTenant !== '' && ! hash_equals($allowedTenant, (string) $tenant->slug)) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        if ($tenant->status !== 'active') {
            return response()->json(['message' => 'Tenant is not active.'], 409);
        }

        $connection = $tenant->socialConnections()
            ->where('platform', 'instagram')
            ->where('status', 'active')
            ->latest('id')
            ->first();

        if (! $connection) {
            return response()->json(['message' => 'Active Instagram connection not found.'], 409);
        }

        $message = $this->firstString(
            $request->input('message'),
            $request->input('text'),
            $request->input('last_input_text'),
            data_get($request->all(), 'contact.last_input_text'),
            data_get($request->all(), 'full_contact_data.last_input_text'),
        );

        if ($message === null) {
            return response()->json(['message' => 'Message text is required.'], 422);
        }

        $contactId = $this->firstString(
            $request->input('contact_id'),
            $request->input('user_id'),
            $request->input('id'),
            data_get($request->all(), 'contact.id'),
            data_get($request->all(), 'full_contact_data.id'),
        );

        $lastInteraction = $this->firstString(
            $request->input('last_interaction'),
            data_get($request->all(), 'contact.last_interaction'),
            data_get($request->all(), 'full_contact_data.last_interaction'),
        );

        $externalEventId = $this->firstString(
            $request->input('event_id'),
            $request->input('message_id'),
        ) ?? 'manychat:'.hash('sha256', implode('|', [
            $contactId ?? 'unknown-contact',
            $lastInteraction ?? 'unknown-time',
            $message,
        ]));

        $sourceHash = hash_hmac(
            'sha256',
            $connection->id.'|dm|'.$externalEventId,
            (string) config('app.key'),
        );

        $existing = SocialInboundEvent::query()
            ->where('source_hash', $sourceHash)
            ->first();

        if ($existing) {
            return response()->json([
                'received' => true,
                'created' => false,
                'event_id' => $existing->id,
            ]);
        }

        $senderName = $this->firstString(
            $request->input('name'),
            $request->input('username'),
            data_get($request->all(), 'contact.name'),
            data_get($request->all(), 'full_contact_data.name'),
        );

        try {
            $event = SocialInboundEvent::query()->create([
                'tenant_id' => $tenant->id,
                'social_connection_id' => $connection->id,
                'platform' => 'instagram',
                'source_kind' => 'dm',
                'source_hash' => $sourceHash,
                'external_event_id' => mb_substr($externalEventId, 0, 255),
                'external_media_id' => null,
                'sender_external_id' => $contactId,
                'sender_username' => $senderName,
                'body' => mb_substr($message, 0, 5000),
                'message_type' => 'text',
                'context' => [
                    'ingestion_source' => 'manychat_external_request',
                    'provider' => 'manychat',
                ],
                'reply_eligible' => false,
                'processing_status' => 'queued',
                'received_at' => $this->date($lastInteraction),
            ]);
        } catch (QueryException $exception) {
            $existing = SocialInboundEvent::query()
                ->where('source_hash', $sourceHash)
                ->first();

            if ($existing) {
                return response()->json([
                    'received' => true,
                    'created' => false,
                    'event_id' => $existing->id,
                ]);
            }

            throw $exception;
        }

        ProcessInstagramInboundEventJob::dispatch(
            (int) $tenant->id,
            (int) $event->id,
        );

        return response()->json([
            'received' => true,
            'created' => true,
            'event_id' => $event->id,
        ]);
    }

    private function date(?string $value): CarbonImmutable
    {
        try {
            if ($value !== null) {
                return CarbonImmutable::parse($value);
            }
        } catch (Throwable) {
            // Use receive time when ManyChat does not provide a parseable timestamp.
        }

        return CarbonImmutable::now();
    }

    private function firstString(mixed ...$values): ?string
    {
        foreach ($values as $value) {
            if (is_scalar($value) && trim((string) $value) !== '') {
                return trim((string) $value);
            }
        }

        return null;
    }
}
