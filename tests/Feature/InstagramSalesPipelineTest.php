<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\SocialConnection;
use App\Models\SocialConversationSignal;
use App\Models\SocialInboundEvent;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Models\User;
use App\Services\Social\CreateAttributedSalesOrder;
use App\Services\Social\SyncInstagramSalesPipeline;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class InstagramSalesPipelineTest extends TestCase
{
    use RefreshDatabase;

    public function test_ai_pipeline_promotes_but_does_not_false_mark_or_downgrade_orders(): void
    {
        config()->set('app.key', 'base64:'.base64_encode(str_repeat('p', 32)));

        [$user, $tenant, $connection] = $this->fixture('ig-sales-ai');
        $service = app(SyncInstagramSalesPipeline::class);

        $leadEvent = $this->event($tenant, $connection, 'sender-one', 'What is the price?');
        $lead = $service->sync(
            $leadEvent,
            $this->signal($leadEvent, 'lead', 'high'),
        );

        $this->assertSame('lead', $lead?->status);
        $this->assertSame('ai', $lead?->status_source);
        $this->assertSame(1, $lead?->event_count);

        $candidateEvent = $this->event($tenant, $connection, 'sender-one', 'Yes, I want it.');
        $candidate = $service->sync(
            $candidateEvent,
            $this->signal(
                $candidateEvent,
                'order_placed',
                'medium',
                explicitOrder: true,
            ),
        );

        $this->assertSame('order_candidate', $candidate?->status);
        $this->assertNull($candidate?->order_placed_at);

        $orderEvent = $this->event(
            $tenant,
            $connection,
            'sender-one',
            'Confirmed, place the order for 32000 AMD.',
        );
        $placed = $service->sync(
            $orderEvent,
            $this->signal(
                $orderEvent,
                'order_placed',
                'high',
                explicitOrder: true,
                amount: 32000,
                currency: 'AMD',
            ),
        );

        $this->assertSame('order_placed', $placed?->status);
        $this->assertSame('high', $placed?->confidence);
        $this->assertSame('32000.00', $placed?->detected_order_amount);
        $this->assertSame('AMD', $placed?->detected_order_currency);

        $thanksEvent = $this->event($tenant, $connection, 'sender-one', 'Thanks!');
        $afterThanks = $service->sync(
            $thanksEvent,
            $this->signal($thanksEvent, 'none', 'low'),
        );

        $this->assertSame('order_placed', $afterThanks?->status);
        $this->assertSame('high', $afterThanks?->confidence);

        $cancelEvent = $this->event($tenant, $connection, 'sender-one', 'Cancel my order.');
        $cancelled = $service->sync(
            $cancelEvent,
            $this->signal(
                $cancelEvent,
                'cancelled',
                'high',
                explicitCancellation: true,
            ),
        );

        $this->assertSame('cancelled', $cancelled?->status);
        $this->assertNotNull($cancelled?->cancelled_at);

        $this->actingAs($user)
            ->getJson('/api/v1/tenants/'.$tenant->slug.'/conversation-intelligence')
            ->assertOk()
            ->assertJsonPath('data.sales_pipeline.stats.conversations', 1)
            ->assertJsonPath('data.sales_pipeline.stats.cancelled', 1)
            ->assertJsonPath('data.sales_pipeline.conversations.0.status', 'cancelled');
    }

    public function test_neutral_first_dm_stays_in_new_stage(): void
    {
        config()->set('app.key', 'base64:'.base64_encode(str_repeat('p', 32)));

        [, $tenant, $connection] = $this->fixture('ig-sales-neutral');
        $service = app(SyncInstagramSalesPipeline::class);

        $event = $this->event(
            $tenant,
            $connection,
            'sender-neutral',
            'Thanks for the information.',
        );

        $conversation = $service->sync(
            $event,
            $this->signal($event, 'none', 'low'),
        );

        $this->assertSame('new', $conversation?->status);
        $this->assertSame('ai', $conversation?->status_source);
        $this->assertSame(1, $conversation?->event_count);
    }

    public function test_manual_order_remains_authoritative_until_manual_order_status_changes(): void
    {
        config()->set('app.key', 'base64:'.base64_encode(str_repeat('p', 32)));

        [, $tenant, $connection] = $this->fixture('ig-sales-manual');
        $pipeline = app(SyncInstagramSalesPipeline::class);
        $orders = app(CreateAttributedSalesOrder::class);

        $leadEvent = $this->event(
            $tenant,
            $connection,
            'sender-two',
            'Is this available?',
        );
        $pipeline->sync(
            $leadEvent,
            $this->signal($leadEvent, 'lead', 'high'),
        );

        $order = $orders->create($tenant, [
            'source' => 'instagram',
            'status' => 'completed',
            'currency' => 'AMD',
            'total_amount' => 45000,
            'social_inbound_event_id' => $leadEvent->id,
            'attribution_method' => 'dm_linked',
            'attribution_confidence' => 'medium',
            'attribution_weight' => 1,
        ]);

        $conversation = \App\Models\SocialInstagramSalesConversation::query()
            ->where('tenant_id', $tenant->id)
            ->firstOrFail();

        $this->assertSame('order_placed', $conversation->status);
        $this->assertSame('manual_order', $conversation->status_source);
        $this->assertSame($order->id, $conversation->social_sales_order_id);

        $aiCancelEvent = $this->event(
            $tenant,
            $connection,
            'sender-two',
            'Cancel it.',
        );
        $afterAiCancellation = $pipeline->sync(
            $aiCancelEvent,
            $this->signal(
                $aiCancelEvent,
                'cancelled',
                'high',
                explicitCancellation: true,
            ),
        );

        $this->assertSame('order_placed', $afterAiCancellation?->status);
        $this->assertSame('manual_order', $afterAiCancellation?->status_source);

        $order->forceFill(['status' => 'cancelled'])->save();
        $orders->syncPipelineStatus($order->refresh());

        $conversation->refresh();
        $this->assertSame('cancelled', $conversation->status);
        $this->assertSame('manual_order', $conversation->status_source);
    }

    public function test_native_instagram_sales_label_is_supported_when_meta_exposes_it(): void
    {
        config()->set('app.key', 'base64:'.base64_encode(str_repeat('p', 32)));

        [, $tenant, $connection] = $this->fixture('ig-sales-native');
        $service = app(SyncInstagramSalesPipeline::class);

        $event = $this->event(
            $tenant,
            $connection,
            'sender-native',
            'Hello',
            ['instagram_sales_label' => 'Order placed'],
        );

        $conversation = $service->sync(
            $event,
            $this->signal($event, 'none', 'low'),
        );

        $this->assertSame('order_placed', $conversation?->status);
        $this->assertSame('instagram_native', $conversation?->status_source);
        $this->assertSame('high', $conversation?->confidence);
        $this->assertSame('Order placed', $conversation?->native_label);
    }

    /** @return array{0:User,1:Tenant,2:SocialConnection} */
    private function fixture(string $slug): array
    {
        $user = User::query()->create([
            'name' => 'Pipeline Owner '.$slug,
            'email' => $slug.'-'.uniqid().'@example.com',
            'password' => 'password-1234',
        ]);

        $tenant = Tenant::query()->create([
            'name' => ucfirst($slug),
            'slug' => $slug.'-'.uniqid(),
            'status' => 'active',
            'timezone' => 'Asia/Yerevan',
        ]);

        $tenant->users()->attach($user->id, ['role' => 'owner']);

        TenantSetting::query()->create([
            'tenant_id' => $tenant->id,
            'conversation_intelligence_enabled' => true,
            'instagram_sales_pipeline_enabled' => true,
        ]);

        $connection = SocialConnection::query()->create([
            'tenant_id' => $tenant->id,
            'platform' => 'instagram',
            'account_id' => 'ig-'.$tenant->id,
            'username' => 'tenant_'.$tenant->id,
            'access_token' => 'test-access-token',
            'scopes' => ['instagram_business_manage_messages'],
            'status' => 'active',
            'connected_at' => now(),
        ]);

        return [$user, $tenant, $connection];
    }

    /** @param array<string,mixed> $context */
    private function event(
        Tenant $tenant,
        SocialConnection $connection,
        string $sender,
        string $body,
        array $context = [],
    ): SocialInboundEvent {
        $id = uniqid('dm-', true);

        return SocialInboundEvent::query()->create([
            'tenant_id' => $tenant->id,
            'social_connection_id' => $connection->id,
            'platform' => 'instagram',
            'source_kind' => 'dm',
            'source_hash' => hash('sha256', $id),
            'external_event_id' => $id,
            'sender_external_id' => $sender,
            'sender_username' => $sender,
            'body' => $body,
            'message_type' => 'text',
            'context' => $context,
            'reply_eligible' => true,
            'processing_status' => 'processed',
            'received_at' => now(),
            'processed_at' => now(),
        ]);
    }

    private function signal(
        SocialInboundEvent $event,
        string $stage,
        string $confidence,
        bool $explicitOrder = false,
        bool $explicitCancellation = false,
        ?float $amount = null,
        ?string $currency = null,
    ): SocialConversationSignal {
        return SocialConversationSignal::query()->create([
            'tenant_id' => $event->tenant_id,
            'social_inbound_event_id' => $event->id,
            'source_kind' => 'dm',
            'locale' => 'en',
            'intent' => $stage === 'none' ? 'other' : 'booking_order',
            'planning_stage' => $stage === 'none'
                ? 'retention'
                : 'ready_to_contact',
            'is_question' => false,
            'confidence' => $confidence,
            'sales_stage' => $stage,
            'sales_confidence' => $confidence,
            'explicit_order' => $explicitOrder,
            'explicit_cancellation' => $explicitCancellation,
            'detected_order_amount' => $amount,
            'detected_order_currency' => $currency,
            'sales_evidence_summary' => $stage === 'none'
                ? null
                : 'Privacy-safe commercial signal.',
            'classified_at' => now(),
        ]);
    }
}
