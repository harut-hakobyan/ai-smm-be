<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\SocialConnection;
use App\Models\SocialInboundEvent;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class SalesAttributionTest extends TestCase
{
    use RefreshDatabase;

    public function test_dm_order_is_recorded_with_encrypted_pii_and_revenue_summary(): void
    {
        config()->set('app.key', 'base64:'.base64_encode(str_repeat('s', 32)));

        [$user, $tenant] = $this->fixture('sales-main');
        $connection = $this->connection($tenant);
        $inbound = SocialInboundEvent::query()->create([
            'tenant_id' => $tenant->id,
            'social_connection_id' => $connection->id,
            'platform' => 'instagram',
            'source_kind' => 'dm',
            'source_hash' => hash('sha256', 'sales-dm-1'),
            'external_event_id' => 'dm-1',
            'sender_external_id' => 'sender-1',
            'sender_username' => 'buyer_one',
            'body' => 'Can I order this?',
            'message_type' => 'text',
            'reply_eligible' => true,
            'processing_status' => 'completed',
            'received_at' => now()->subMinute(),
            'processed_at' => now()->subSeconds(30),
        ]);

        $response = $this->actingAs($user)->postJson(
            '/api/v1/tenants/'.$tenant->slug.'/sales-orders',
            [
                'source' => 'instagram',
                'status' => 'completed',
                'currency' => 'AMD',
                'total_amount' => 32000,
                'customer_name' => 'Private Customer',
                'customer_phone' => '+37400000000',
                'social_inbound_event_id' => $inbound->id,
                'attribution_method' => 'dm_linked',
                'attribution_confidence' => 'medium',
                'attribution_weight' => 1,
            ],
        );

        $response
            ->assertCreated()
            ->assertJsonPath('data.source', 'instagram')
            ->assertJsonPath('data.total_amount', 32000)
            ->assertJsonPath('data.attributions.0.social_inbound_event_id', $inbound->id)
            ->assertJsonPath('data.attributions.0.attribution_method', 'dm_linked')
            ->assertJsonPath('data.attributions.0.confidence', 'medium')
            ->assertJsonPath('data.attributions.0.attributed_revenue', 32000);

        $storedName = DB::table('social_sales_orders')
            ->where('tenant_id', $tenant->id)
            ->value('customer_name');

        $this->assertNotSame('Private Customer', $storedName);

        $this->actingAs($user)
            ->getJson('/api/v1/tenants/'.$tenant->slug.'/sales-attribution')
            ->assertOk()
            ->assertJsonPath('data.summary.orders', 1)
            ->assertJsonPath('data.summary.completed_orders', 1)
            ->assertJsonPath('data.summary.attributed_orders', 1)
            ->assertJsonPath('data.summary.revenue_by_currency.AMD', 32000)
            ->assertJsonPath('data.summary.attributed_revenue_by_currency.AMD', 32000)
            ->assertJsonPath('data.summary.measurement_readiness.coverage_percent', 100);
    }

    public function test_late_attribution_is_weighted_and_cannot_exceed_one_hundred_percent(): void
    {
        config()->set('app.key', 'base64:'.base64_encode(str_repeat('s', 32)));

        [$user, $tenant] = $this->fixture('sales-late');

        $created = $this->actingAs($user)->postJson(
            '/api/v1/tenants/'.$tenant->slug.'/sales-orders',
            [
                'source' => 'manual',
                'status' => 'confirmed',
                'currency' => 'AMD',
                'total_amount' => 50000,
            ],
        )->assertCreated();

        $orderId = (int) $created->json('data.id');

        $this->actingAs($user)->postJson(
            '/api/v1/tenants/'.$tenant->slug.'/sales-orders/'.$orderId.'/attributions',
            [
                'revenue_opportunity_id' => 'opp-sales-001',
                'attribution_method' => 'manual',
                'attribution_confidence' => 'low',
                'attribution_weight' => 0.6,
            ],
        )
            ->assertCreated()
            ->assertJsonPath('data.attributions.0.revenue_opportunity_id', 'opp-sales-001')
            ->assertJsonPath('data.attributions.0.attributed_revenue', 30000);

        $this->actingAs($user)->postJson(
            '/api/v1/tenants/'.$tenant->slug.'/sales-orders/'.$orderId.'/attributions',
            [
                'revenue_opportunity_id' => 'opp-sales-002',
                'attribution_method' => 'assisted',
                'attribution_confidence' => 'low',
                'attribution_weight' => 0.5,
            ],
        )
            ->assertStatus(422)
            ->assertJsonValidationErrors('attribution_weight');

        $this->actingAs($user)->patchJson(
            '/api/v1/tenants/'.$tenant->slug.'/sales-orders/'.$orderId,
            ['total_amount' => 60000],
        )
            ->assertOk()
            ->assertJsonPath('data.total_amount', 60000)
            ->assertJsonPath('data.attributions.0.attributed_revenue', 36000);
    }

    public function test_pending_orders_do_not_inflate_realized_revenue(): void
    {
        config()->set('app.key', 'base64:'.base64_encode(str_repeat('s', 32)));

        [$user, $tenant] = $this->fixture('sales-pending');

        $created = $this->actingAs($user)->postJson(
            '/api/v1/tenants/'.$tenant->slug.'/sales-orders',
            [
                'source' => 'manual',
                'status' => 'pending',
                'currency' => 'AMD',
                'total_amount' => 90000,
            ],
        )->assertCreated();

        $orderId = (int) $created->json('data.id');

        $this->actingAs($user)
            ->getJson('/api/v1/tenants/'.$tenant->slug.'/sales-attribution')
            ->assertOk()
            ->assertJsonPath('data.summary.orders', 1)
            ->assertJsonPath('data.summary.pending_orders', 1)
            ->assertJsonPath('data.summary.revenue_by_currency', []);

        $this->actingAs($user)
            ->patchJson(
                '/api/v1/tenants/'.$tenant->slug.'/sales-orders/'.$orderId,
                ['status' => 'confirmed'],
            )
            ->assertOk();

        $this->actingAs($user)
            ->getJson('/api/v1/tenants/'.$tenant->slug.'/sales-attribution')
            ->assertOk()
            ->assertJsonPath('data.summary.confirmed_orders', 1)
            ->assertJsonPath('data.summary.revenue_by_currency.AMD', 90000);
    }

    public function test_cross_tenant_inbound_event_cannot_be_attributed(): void
    {
        config()->set('app.key', 'base64:'.base64_encode(str_repeat('s', 32)));

        [$user, $tenant] = $this->fixture('sales-safe');
        [, $other] = $this->fixture('sales-other');
        $connection = $this->connection($other);

        $inbound = SocialInboundEvent::query()->create([
            'tenant_id' => $other->id,
            'social_connection_id' => $connection->id,
            'platform' => 'instagram',
            'source_kind' => 'dm',
            'source_hash' => hash('sha256', 'cross-tenant-dm'),
            'external_event_id' => 'other-dm',
            'received_at' => now(),
        ]);

        $this->actingAs($user)->postJson(
            '/api/v1/tenants/'.$tenant->slug.'/sales-orders',
            [
                'source' => 'instagram',
                'status' => 'confirmed',
                'currency' => 'AMD',
                'total_amount' => 10000,
                'social_inbound_event_id' => $inbound->id,
            ],
        )->assertNotFound();

        $this->assertDatabaseCount('social_sales_orders', 0);
    }

    /** @return array{0:User,1:Tenant} */
    private function fixture(string $slug): array
    {
        $user = User::query()->create([
            'name' => 'Sales Owner '.$slug,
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

        return [$user, $tenant];
    }

    private function connection(Tenant $tenant): SocialConnection
    {
        return SocialConnection::query()->create([
            'tenant_id' => $tenant->id,
            'platform' => 'instagram',
            'account_id' => 'ig-'.$tenant->id,
            'username' => 'tenant_'.$tenant->id,
            'access_token' => 'test-access-token',
            'scopes' => [],
            'status' => 'active',
            'connected_at' => now(),
        ]);
    }
}
