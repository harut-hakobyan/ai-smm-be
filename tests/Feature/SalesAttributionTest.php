<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\BusinessKnowledgeItem;
use App\Models\PaidGrowthAdDraft;
use App\Models\PaidGrowthExecutionPackage;
use App\Models\PaidGrowthMetaExecution;
use App\Models\PaidGrowthMetaPerformanceSnapshot;
use App\Models\PaidGrowthPlan;
use App\Models\PaidGrowthPlanItem;
use App\Models\PaidGrowthRun;
use App\Models\SocialConnection;
use App\Models\SocialInboundEvent;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Social\BuildPaidGrowthLearningIntelligence;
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

    public function test_paid_meta_execution_can_be_linked_to_order_and_inherits_paid_opportunity(): void
    {
        config()->set('app.key', 'base64:'.base64_encode(str_repeat('s', 32)));

        [$user, $tenant] = $this->fixture('sales-paid');
        $execution = $this->paidExecution($tenant, $user, 'opp-paid-001');

        $this->actingAs($user)->postJson(
            '/api/v1/tenants/'.$tenant->slug.'/sales-orders',
            [
                'source' => 'manual',
                'status' => 'completed',
                'currency' => 'AMD',
                'total_amount' => 42000,
                'paid_growth_meta_execution_id' => $execution->id,
                'attribution_weight' => 1,
            ],
        )
            ->assertCreated()
            ->assertJsonPath(
                'data.attributions.0.paid_growth_meta_execution_id',
                $execution->id,
            )
            ->assertJsonPath('data.attributions.0.attribution_method', 'paid_ad_linked')
            ->assertJsonPath('data.attributions.0.confidence', 'medium')
            ->assertJsonPath('data.attributions.0.revenue_opportunity_id', 'opp-paid-001')
            ->assertJsonPath('data.attributions.0.paid_ad_id', 'ad-test-1')
            ->assertJsonPath('data.attributions.0.paid_product_name', 'Premium Rose Bouquet')
            ->assertJsonPath('data.attributions.0.attributed_revenue', 42000);

        BusinessKnowledgeItem::query()->create([
            'tenant_id' => $tenant->id,
            'kind' => 'product',
            'title' => 'Premium Rose Bouquet',
            'content' => 'Verified product economics for testing.',
            'metadata' => ['gross_margin_percent' => 50],
            'source_type' => 'manual',
            'active' => true,
            'verified_at' => now(),
            'created_by_user_id' => $user->id,
            'updated_by_user_id' => $user->id,
        ]);

        PaidGrowthMetaPerformanceSnapshot::query()->create([
            'tenant_id' => $tenant->id,
            'paid_growth_meta_execution_id' => $execution->id,
            'account_currency' => 'AMD',
            'spend' => 10000,
            'impressions' => 2500,
            'clicks' => 120,
            'reach' => 2100,
            'derived_metrics' => [
                'message_conversations' => 6,
                'lead_actions' => 2,
                'purchase_actions' => 1,
                'purchase_value' => 42000,
                'reported_roas' => 4.2,
                'ctr_percent' => 4.8,
            ],
            'observed_at' => now(),
        ]);

        $learning = app(BuildPaidGrowthLearningIntelligence::class)
            ->build($tenant, 120);
        $actual = collect($learning['prediction_vs_actual'])
            ->firstWhere('execution_id', $execution->id);

        $this->assertSame(1, $actual['attributed_order_count']);
        $this->assertSame(42000.0, $actual['attributed_revenue']);
        $this->assertSame(4.2, $actual['measured_roas_from_attribution']);
        $this->assertSame(50.0, $actual['verified_gross_margin_percent']);
        $this->assertSame(11000.0, $actual['estimated_contribution_after_ad_spend']);
        $this->assertTrue($actual['profit_ready']);
    }

    public function test_cross_tenant_paid_execution_cannot_be_attributed(): void
    {
        config()->set('app.key', 'base64:'.base64_encode(str_repeat('s', 32)));

        [$user, $tenant] = $this->fixture('sales-paid-safe');
        [$otherUser, $other] = $this->fixture('sales-paid-other');
        $execution = $this->paidExecution($other, $otherUser, 'opp-other');

        $this->actingAs($user)->postJson(
            '/api/v1/tenants/'.$tenant->slug.'/sales-orders',
            [
                'source' => 'manual',
                'status' => 'confirmed',
                'currency' => 'AMD',
                'total_amount' => 18000,
                'paid_growth_meta_execution_id' => $execution->id,
            ],
        )->assertNotFound();

        $this->assertDatabaseCount('social_sales_orders', 0);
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

    private function paidExecution(
        Tenant $tenant,
        User $user,
        string $opportunityId,
    ): PaidGrowthMetaExecution {
        $run = PaidGrowthRun::query()->create([
            'tenant_id' => $tenant->id,
            'status' => 'completed',
            'trigger' => 'manual',
            'request' => [],
            'context_snapshot' => [],
            'result' => [],
            'started_at' => now()->subMinute(),
            'completed_at' => now(),
        ]);

        $plan = PaidGrowthPlan::query()->create([
            'tenant_id' => $tenant->id,
            'paid_growth_run_id' => $run->id,
            'status' => 'active',
            'execution_mode' => 'planning_only',
            'objective' => 'orders',
            'currency' => 'AMD',
            'confidence' => 84,
            'summary' => 'Paid attribution test plan.',
            'rules' => [],
            'planned_at' => now(),
        ]);

        $item = PaidGrowthPlanItem::query()->create([
            'tenant_id' => $tenant->id,
            'paid_growth_plan_id' => $plan->id,
            'sequence' => 1,
            'revenue_opportunity_id' => $opportunityId,
            'product_key' => 'premium_rose_bouquet',
            'product_name' => 'Premium Rose Bouquet',
            'commercial_goal' => 'direct_order',
            'primary_kpi' => 'orders',
            'audience_type' => 'broad_acquisition',
            'audience_hypothesis' => 'Commercial test audience.',
            'audience_constraints' => [],
            'creative_asset_ids' => [],
            'creative_direction' => 'Use the real product asset.',
            'destination' => 'instagram_dm',
            'optimization_goal' => 'messaging_conversation',
            'budget_share_percent' => 100,
            'priority_score' => 85,
            'confidence' => 84,
            'readiness' => 'planning_only',
            'evidence' => [],
            'assumptions' => [],
            'safety_constraints' => [],
        ]);

        $draft = PaidGrowthAdDraft::query()->create([
            'tenant_id' => $tenant->id,
            'paid_growth_plan_id' => $plan->id,
            'paid_growth_plan_item_id' => $item->id,
            'created_by_user_id' => $user->id,
            'status' => 'approved',
            'version' => 1,
            'objective_intent' => 'direct_order',
            'destination' => 'instagram_dm',
            'currency' => 'AMD',
            'daily_budget' => 3000,
            'selected_ad_account_id' => 'act_test_1',
            'commercial_snapshot' => [],
            'targeting_snapshot' => [],
            'creative_snapshot' => [],
            'meta_payload_preview' => [],
            'readiness' => [],
            'safety_constraints' => [],
            'approved_by_user_id' => $user->id,
            'approved_at' => now(),
        ]);

        $package = PaidGrowthExecutionPackage::query()->create([
            'tenant_id' => $tenant->id,
            'paid_growth_ad_draft_id' => $draft->id,
            'created_by_user_id' => $user->id,
            'status' => 'approved',
            'version' => 1,
            'graph_version' => 'v24.0',
            'ad_account_id' => 'act_test_1',
            'page_id' => 'page_test_1',
            'instagram_actor_id' => 'ig_test_1',
            'currency' => 'AMD',
            'daily_budget_major' => 3000,
            'daily_budget_minor' => 300000,
            'copy_snapshot' => [],
            'campaign_payload' => [],
            'adset_payload' => [],
            'creative_payload' => [],
            'ad_payload' => [],
            'readiness' => [],
            'safety_constraints' => [],
            'approved_by_user_id' => $user->id,
            'approved_at' => now(),
        ]);

        return PaidGrowthMetaExecution::query()->create([
            'tenant_id' => $tenant->id,
            'paid_growth_execution_package_id' => $package->id,
            'created_by_user_id' => $user->id,
            'status' => 'created_paused',
            'mode' => 'paused_create',
            'graph_version' => 'v24.0',
            'ad_account_id' => 'act_test_1',
            'campaign_id' => 'campaign-test-1',
            'adset_id' => 'adset-test-1',
            'creative_id' => 'creative-test-1',
            'ad_id' => 'ad-test-1',
            'package_snapshot_hash' => hash('sha256', 'paid-test-'.$tenant->id),
            'preflight' => [],
            'responses' => [],
            'rollback' => [],
            'safety_snapshot' => [],
            'started_at' => now()->subMinute(),
            'completed_at' => now(),
        ]);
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
