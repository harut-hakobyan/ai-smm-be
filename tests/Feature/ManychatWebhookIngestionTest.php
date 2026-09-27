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

final class ManychatWebhookIngestionTest extends TestCase
{
    use RefreshDatabase;

    public function test_manychat_dm_is_ingested_once_for_configured_tenant(): void
    {
        config()->set('app.key', 'base64:'.base64_encode(str_repeat('m', 32)));
        config()->set('social.manychat.webhook_secret', 'manychat-test-secret');
        config()->set('social.manychat.tenant_slug', 'tour-armenia-83ytup');

        Queue::fake();

        $tenant = Tenant::query()->create([
            'name' => 'Tour Armenia',
            'slug' => 'tour-armenia-83ytup',
            'status' => 'active',
            'timezone' => 'Asia/Yerevan',
        ]);

        TenantSetting::query()->create([
            'tenant_id' => $tenant->id,
            'conversation_intelligence_enabled' => true,
        ]);

        $connection = SocialConnection::query()->create([
            'tenant_id' => $tenant->id,
            'platform' => 'instagram',
            'account_id' => 'ig-tour-armenia',
            'username' => 'tour_armenia_com',
            'access_token' => 'test-access-token',
            'scopes' => ['instagram_business_manage_messages'],
            'status' => 'active',
            'connected_at' => now(),
        ]);

        $payload = [
            'id' => 'manychat-contact-123',
            'name' => 'Test Customer',
            'last_input_text' => 'How much is a private tour?',
            'last_interaction' => '2026-09-27T22:30:00+04:00',
        ];

        $headers = ['X-AI-SMM-Webhook-Secret' => 'manychat-test-secret'];

        $first = $this->withHeaders($headers)
            ->postJson('/api/v1/webhooks/manychat/tour-armenia-83ytup', $payload)
            ->assertOk()
            ->assertJsonPath('received', true)
            ->assertJsonPath('created', true);

        $event = SocialInboundEvent::query()->firstOrFail();

        $this->assertSame($tenant->id, $event->tenant_id);
        $this->assertSame($connection->id, $event->social_connection_id);
        $this->assertSame('instagram', $event->platform);
        $this->assertSame('dm', $event->source_kind);
        $this->assertSame('manychat-contact-123', $event->sender_external_id);
        $this->assertSame('Test Customer', $event->sender_username);
        $this->assertSame('How much is a private tour?', $event->body);
        $this->assertSame('manychat_external_request', $event->context['ingestion_source']);
        $this->assertFalse($event->reply_eligible);
        $this->assertSame('queued', $event->processing_status);

        Queue::assertPushed(
            ProcessInstagramInboundEventJob::class,
            fn (ProcessInstagramInboundEventJob $job): bool =>
                $job->tenantId === $tenant->id
                && $job->eventId === $event->id,
        );

        $this->withHeaders($headers)
            ->postJson('/api/v1/webhooks/manychat/tour-armenia-83ytup', $payload)
            ->assertOk()
            ->assertJsonPath('created', false)
            ->assertJsonPath('event_id', $event->id);

        $this->assertSame(1, SocialInboundEvent::query()->count());
        Queue::assertPushed(ProcessInstagramInboundEventJob::class, 1);
    }

    public function test_manychat_webhook_rejects_bad_secret_and_other_tenant(): void
    {
        config()->set('app.key', 'base64:'.base64_encode(str_repeat('m', 32)));
        config()->set('social.manychat.webhook_secret', 'manychat-test-secret');
        config()->set('social.manychat.tenant_slug', 'tour-armenia-83ytup');

        $tour = Tenant::query()->create([
            'name' => 'Tour Armenia',
            'slug' => 'tour-armenia-83ytup',
            'status' => 'active',
            'timezone' => 'Asia/Yerevan',
        ]);

        $other = Tenant::query()->create([
            'name' => 'Other Tenant',
            'slug' => 'other-tenant',
            'status' => 'active',
            'timezone' => 'Asia/Yerevan',
        ]);

        foreach ([$tour, $other] as $tenant) {
            SocialConnection::query()->create([
                'tenant_id' => $tenant->id,
                'platform' => 'instagram',
                'account_id' => 'ig-'.$tenant->id,
                'username' => 'tenant_'.$tenant->id,
                'access_token' => 'test-access-token',
                'scopes' => ['instagram_business_manage_messages'],
                'status' => 'active',
                'connected_at' => now(),
            ]);
        }

        $payload = [
            'id' => 'contact-1',
            'last_input_text' => 'Hello',
            'last_interaction' => '2026-09-27T22:30:00+04:00',
        ];

        $this->withHeaders(['X-AI-SMM-Webhook-Secret' => 'wrong'])
            ->postJson('/api/v1/webhooks/manychat/tour-armenia-83ytup', $payload)
            ->assertUnauthorized();

        $this->withHeaders(['X-AI-SMM-Webhook-Secret' => 'manychat-test-secret'])
            ->postJson('/api/v1/webhooks/manychat/other-tenant', $payload)
            ->assertNotFound();

        $this->assertSame(0, SocialInboundEvent::query()->count());
    }
}
