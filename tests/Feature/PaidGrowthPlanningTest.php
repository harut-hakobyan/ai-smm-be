<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\BusinessKnowledgeItem;
use App\Models\BusinessProfile;
use App\Models\PaidGrowthPlan;
use App\Models\PaidGrowthRun;
use App\Models\SocialRevenueIntelligenceRun;
use App\Models\SocialSourceAsset;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Models\User;
use App\Services\Social\PlanTenantPaidGrowth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

final class PaidGrowthPlanningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('social.openai.api_key', 'test-key');
        config()->set('social.openai.paid_growth.enabled', true);
        config()->set('social.openai.paid_growth.model', 'gpt-5.6');
        config()->set('social.openai.paid_growth.execution_enabled', false);
        config()->set('social.openai.market.enabled', false);
        config()->set('social.openai.trends.enabled', false);
    }

    public function test_paid_growth_normalizes_budget_and_never_allows_execution(): void
    {
        [$user, $tenant] = $this->fixture('Muse Paid', 'muse-paid');
        $asset = $this->realAsset($tenant);

        Http::fake([
            'https://api.openai.com/v1/responses' => Http::response(
                $this->paidGrowthResponse(
                    productName: '51 Red Roses',
                    assetId: $asset->id,
                    shares: [80, 80],
                ),
                200,
            ),
        ]);

        $plan = app(PlanTenantPaidGrowth::class)->plan(
            tenant: $tenant,
            request: [
                'daily_test_budget' => 10000,
                'currency' => 'AMD',
                'max_items' => 5,
            ],
            trigger: 'test',
        );

        $this->assertSame('planning_only', $plan->execution_mode);
        $this->assertFalse(
            (bool) ($plan->rules['real_money_execution_allowed'] ?? true),
        );
        $this->assertTrue(
            (bool) ($plan->rules['human_approval_required'] ?? false),
        );
        $this->assertSame('10000.00', (string) $plan->max_daily_budget_guardrail);
        $this->assertCount(2, $plan->items);

        $this->assertSame(
            100.0,
            round((float) $plan->items->sum('budget_share_percent'), 2),
        );
        $this->assertSame(
            10000.0,
            round(
                $plan->items->sum(
                    fn ($item): float => (float) $item->suggested_daily_budget,
                ),
                2,
            ),
        );

        foreach ($plan->items as $item) {
            $this->assertSame('needs_meta_capability', $item->readiness);
            $this->assertSame([$asset->id], $item->creative_asset_ids);
            $this->assertTrue(
                (bool) ($item->safety_constraints['requires_human_approval'] ?? false),
            );
            $this->assertTrue(
                (bool) ($item->safety_constraints['requires_meta_ads_connection'] ?? false),
            );
        }

        $this->actingAs($user)
            ->postJson('/api/v1/tenants/'.$tenant->slug.'/paid-growth/execute')
            ->assertNotFound();
    }

    public function test_paid_growth_rejects_unverified_product_even_when_ai_recommends_it(): void
    {
        [, $tenant] = $this->fixture('Muse Safe Paid', 'muse-safe-paid');
        $asset = $this->realAsset($tenant);

        Http::fake([
            'https://api.openai.com/v1/responses' => Http::response(
                $this->paidGrowthResponse(
                    productName: 'Peony Bouquet',
                    assetId: $asset->id,
                    shares: [100],
                ),
                200,
            ),
        ]);

        try {
            app(PlanTenantPaidGrowth::class)->plan(
                tenant: $tenant,
                request: [
                    'daily_test_budget' => 5000,
                    'currency' => 'AMD',
                    'max_items' => 3,
                ],
                trigger: 'test',
            );

            $this->fail('Expected unverified product recommendation to be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString(
                'no items that matched verified tenant products',
                mb_strtolower($exception->getMessage()),
            );
        }

        $this->assertSame(
            0,
            PaidGrowthPlan::query()
                ->where('tenant_id', $tenant->id)
                ->count(),
        );

        $run = PaidGrowthRun::query()
            ->where('tenant_id', $tenant->id)
            ->latest('id')
            ->firstOrFail();

        $this->assertSame('failed', $run->status);
    }

    public function test_paid_growth_is_tenant_isolated(): void
    {
        [, $first] = $this->fixture('First Paid', 'first-paid');
        [, $second] = $this->fixture('Second Paid', 'second-paid');
        $asset = $this->realAsset($first);

        Http::fake([
            'https://api.openai.com/v1/responses' => Http::response(
                $this->paidGrowthResponse(
                    productName: '51 Red Roses',
                    assetId: $asset->id,
                    shares: [100],
                ),
                200,
            ),
        ]);

        app(PlanTenantPaidGrowth::class)->plan(
            tenant: $first,
            request: ['daily_test_budget' => 7500, 'currency' => 'AMD'],
            trigger: 'test',
        );

        $this->assertSame(
            1,
            PaidGrowthPlan::query()
                ->where('tenant_id', $first->id)
                ->count(),
        );
        $this->assertSame(
            0,
            PaidGrowthPlan::query()
                ->where('tenant_id', $second->id)
                ->count(),
        );
    }

    /** @return array{0:User,1:Tenant} */
    private function fixture(string $name, string $slug): array
    {
        $user = User::query()->create([
            'name' => $name.' Owner',
            'email' => $slug.'-'.uniqid().'@example.com',
            'password' => 'password-1234',
        ]);

        $tenant = Tenant::query()->create([
            'name' => $name,
            'slug' => $slug.'-'.uniqid(),
            'status' => 'active',
            'timezone' => 'Asia/Yerevan',
        ]);

        $tenant->users()->attach($user->id, ['role' => 'owner']);

        BusinessProfile::query()->create([
            'tenant_id' => $tenant->id,
            'business_name' => $name,
            'industry' => 'Flower shop',
            'description' => 'Flower retailer and delivery business.',
            'city' => 'Yerevan',
            'languages' => ['hy', 'ru', 'en'],
            'goals' => ['orders', 'revenue'],
        ]);

        TenantSetting::query()->create([
            'tenant_id' => $tenant->id,
            'autopilot_enabled' => false,
            'publishing_enabled' => false,
            'approval_mode' => 'approval_required',
            'agent_overrides' => ['paid_growth' => true],
        ]);

        BusinessKnowledgeItem::query()->create([
            'tenant_id' => $tenant->id,
            'kind' => 'product',
            'title' => '51 Red Roses',
            'content' => '51 Red Roses is a verified tenant product.',
            'language' => 'en',
            'source_type' => 'manual',
            'active' => true,
            'verified_at' => now(),
        ]);

        SocialRevenueIntelligenceRun::query()->create([
            'tenant_id' => $tenant->id,
            'status' => 'completed',
            'request' => [],
            'context_snapshot' => [],
            'result' => [
                'summary' => 'Verified tenant product is suitable for a controlled revenue-focused test.',
                'confidence' => 'high',
                'market_scope' => [
                    'label' => 'Yerevan',
                    'basis' => 'verified tenant context',
                ],
                'objective' => [
                    'primary' => 'orders',
                    'optimization_rule' => 'orders first',
                ],
                'funnel_diagnosis' => [
                    'primary_bottleneck' => 'purchase_intent',
                    'summary' => 'More qualified purchase demand is needed.',
                    'evidence' => ['verified product exists'],
                ],
                'portfolio_strategy' => [
                    'exploit_percent' => 80,
                    'explore_percent' => 20,
                    'rationale' => 'Exploit verified product evidence.',
                ],
                'opportunities' => [[
                    'id' => 'rev-red-roses',
                    'title' => 'Sell 51 Red Roses',
                    'product_or_offer' => '51 Red Roses',
                    'commercial_goal' => 'direct_order',
                    'funnel_stage' => 'intent',
                    'target_audience' => 'Gift buyers in the verified service market',
                    'sales_score' => 90,
                    'confidence' => 'high',
                    'purchase_intent_score' => 90,
                    'tenant_fit_score' => 100,
                    'market_demand_score' => 80,
                    'seasonality_score' => 70,
                    'media_readiness_score' => 80,
                    'competition_opportunity_score' => 60,
                    'expected_value_class' => 'high',
                    'recommended_formats' => ['photo'],
                    'offer_angle' => 'Use verified product presentation only.',
                    'cta_strategy' => 'Order inquiry',
                    'evidence' => ['verified product exists'],
                    'assumptions' => [],
                    'required_media' => [],
                    'execution_readiness' => 'ready',
                    'test_type' => 'exploit',
                    'rationale' => 'Strong verified fit.',
                ]],
                'next_measurements' => ['orders'],
                'data_gaps' => [],
            ],
            'started_at' => now()->subMinute(),
            'completed_at' => now(),
        ]);

        return [$user, $tenant];
    }

    private function realAsset(Tenant $tenant): SocialSourceAsset
    {
        return SocialSourceAsset::query()->create([
            'tenant_id' => $tenant->id,
            'status' => 'active',
            'ai_enabled' => true,
            'asset_type' => 'image',
            'source_type' => 'upload',
            'disk' => 'local',
            'path' => 'tests/rose-bouquet.jpg',
            'original_name' => 'rose-bouquet.jpg',
            'mime_type' => 'image/jpeg',
            'bytes' => 1000,
            'width' => 1080,
            'height' => 1350,
            'orientation' => 'vertical',
            'title' => '51 Red Roses',
            'alt_text' => 'A real tenant-owned bouquet of 51 red roses.',
            'tags' => ['red roses', 'bouquet', 'gift'],
            'metadata' => [
                'image_profile' => [
                    'profile_version' => 2,
                    'summary' => 'Real bouquet of red roses.',
                    'domain_summary' => 'Flower product photo.',
                    'business_entities' => [[
                        'category' => 'flower_product',
                        'name' => 'red roses bouquet',
                        'confidence' => 'high',
                        'prominence' => 'primary',
                        'evidence' => 'Red roses fill the frame.',
                    ]],
                    'business_attributes' => [],
                    'occasion_fit' => ['gift'],
                    'confidence' => 'high',
                ],
            ],
        ]);
    }

    /**
     * @param list<int> $shares
     * @return array<string,mixed>
     */
    private function paidGrowthResponse(
        string $productName,
        int $assetId,
        array $shares,
    ): array {
        $items = [];

        foreach ($shares as $index => $share) {
            $items[] = [
                'market_opportunity_uuid' => '',
                'revenue_opportunity_id' => 'rev-red-roses',
                'product_name' => $productName,
                'commercial_goal' => 'direct_order',
                'primary_kpi' => 'orders',
                'audience_type' => 'broad_acquisition',
                'audience_hypothesis' => 'Broad gift buyers in the verified Yerevan service market.',
                'geography' => [
                    'country' => 'AM',
                    'region' => 'Yerevan',
                    'city' => 'Yerevan',
                ],
                'exclusions' => [],
                'creative_asset_ids' => [$assetId],
                'creative_direction' => 'Use the real 51 Red Roses photo with a purchase-oriented message.',
                'destination' => 'instagram_dm',
                'optimization_goal' => 'messaging_conversation',
                'budget_share_percent' => $share,
                'priority_score' => 90 - $index,
                'confidence' => 88,
                'evidence' => [
                    'Revenue Intelligence ranks the verified product highly.',
                    'A matching real tenant-owned source image is available.',
                ],
                'assumptions' => [
                    'Meta Ads connection is not yet available for execution.',
                ],
            ];
        }

        return [
            'status' => 'completed',
            'output' => [[
                'type' => 'message',
                'role' => 'assistant',
                'content' => [[
                    'type' => 'output_text',
                    'text' => json_encode([
                        'summary' => 'Planning-only paid growth portfolio.',
                        'confidence' => 88,
                        'items' => $items,
                    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                    'annotations' => [],
                ]],
            ]],
        ];
    }
}
