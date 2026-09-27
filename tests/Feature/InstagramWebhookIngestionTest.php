<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\ProcessInstagramInboundEventJob;
use App\Models\SocialConnection;
use App\Models\SocialInboundEvent;
use App\Models\Tenant;
use App\Models\TenantSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class InstagramWebhookIngestionTest extends TestCase
{
    use RefreshDatabase;

    public function test_webhook_event_is_preserved_when_conversation_intelligence_is_disabled(): void
    {
        config()->set('app.key', 'base64:'.base64_encode(str_repeat('w', 32)));
        config()->set('social.instagram.client_secret', 'webhook-secret');

        Queue::fake();

        $tenant = Tenant::query()->create([
            'name' => 'Webhook Tenant',
            'slug' => 'webhook-tenant',
            'status' => 'active',
            'timezone' => 'Asia/Yerevan',
        ]);

        TenantSetting::query()->create([
            'tenant_id' => $tenant->id,
            'conversation_intelligence_enabled' => false,
        ]);

        $connection = SocialConnection::query()->create([
            'tenant_id' => $tenant->id,
            'platform' => 'instagram',
            'account_id' => 'ig-account-1',
            'username' => 'webhook_tenant',
            'access_token' => 'test-access-token',
            'scopes' => ['instagram_business_manage_messages'],
            'status' => 'active',
            'connected_at' => now(),
        ]);

        $payload = [
            'object' => 'instagram',
            'entry' => [[
                'id' => 'ig-account-1',
                'time' => now()->timestamp,
                'messaging' => [[
                    'sender' => ['id' => 'sender-1'],
                    'recipient' => ['id' => 'ig-account-1'],
                    'timestamp' => now()->getTimestampMs(),
                    'message' => [
                        'mid' => 'mid-disabled-agent',
                        'text' => 'How much is it?',
                    ],
                ]],
            ]],
        ];

        $raw = json_encode($payload, JSON_THROW_ON_ERROR);
        $signature = 'sha256='.hash_hmac('sha256', $raw, 'webhook-secret');

        $this->call(
            'POST',
            '/api/v1/webhooks/instagram',
            [],
            [],
            [],
            [
                'HTTP_X_HUB_SIGNATURE_256' => $signature,
                'CONTENT_TYPE' => 'application/json',
            ],
            $raw,
        )
            ->assertOk()
            ->assertJsonPath('accepted', 1);

        $event = SocialInboundEvent::query()->firstOrFail();

        $this->assertSame($tenant->id, $event->tenant_id);
        $this->assertSame($connection->id, $event->social_connection_id);
        $this->assertSame('dm', $event->source_kind);
        $this->assertSame('mid-disabled-agent', $event->external_event_id);
        $this->assertSame('queued', $event->processing_status);
        $this->assertNotNull($connection->fresh()->last_webhook_at);

        Queue::assertPushed(
            ProcessInstagramInboundEventJob::class,
            fn (ProcessInstagramInboundEventJob $job): bool =>
                $job->tenantId === $tenant->id
                && $job->eventId === $event->id,
        );
    }
}
