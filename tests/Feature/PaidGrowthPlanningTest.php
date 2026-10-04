<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\BusinessKnowledgeItem;
use App\Models\BusinessProfile;
use App\Models\MarketIntelligenceRun;
use App\Models\MarketIntelligenceSignal;
use App\Models\PaidGrowthPlan;
use App\Models\PaidGrowthRun;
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
        config()->set('social.openai.market.enabled', true);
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

    public function test_paid_growth_rejects_media_mismatched_product_even_when_ai_recommends_it(): void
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

            $this->fail('Expected media-mismatched product recommendation to be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString(
                'no items grounded in verified tenant products or current tenant media',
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

        $marketRun = MarketIntelligenceRun::query()->create([
            'tenant_id' => $tenant->id,
            'status' => 'completed',
            'trigger' => 'test',
            'market_country' => 'AM',
            'market_region' => 'Yerevan',
            'market_city' => 'Yerevan',
            'industry' => 'Flower shop',
            'category' => 'flowers',
            'sources_count' => 3,
            'signals_count' => 1,
            'opportunities_count' => 0,
            'confidence' => 85,
            'request' => ['lookback_days' => 30],
            'summary' => [
                'summary' => 'Current Yerevan flower market shows active gifting demand.',
                'market_state' => [
                    'demand_direction' => 'rising',
                    'competition_level' => 'high',
                ],
                'market_demographics' => [
                    'verification_level' => 'verified_segment',
                    'recommended_age_range' => '25–44',
                    'primary_age_bands' => ['25-34', '35-44'],
                    'secondary_age_bands' => ['18-24', '45-54'],
                    'confidence' => 86,
                    'rationale' => 'Independent market sources converge on ages 25–44.',
                    'source_types' => ['platform_ad_api', 'ecommerce_research', 'gifting_survey'],
                    'evidence_urls' => [
                        'https://market-one.example/demographics',
                        'https://market-two.example/ecommerce',
                        'https://market-three.example/gifting',
                    ],
                    'caveat' => 'External market evidence, not tenant history.',
                ],
            ],
            'started_at' => now()->subMinute(),
            'completed_at' => now(),
        ]);

        MarketIntelligenceSignal::query()->create([
            'tenant_id' => $tenant->id,
            'market_intelligence_run_id' => $marketRun->id,
            'signal_type' => 'occasion',
            'subject_key' => 'gift_flowers',
            'title' => 'Current gifting demand',
            'direction' => 'rising',
            'score' => 90,
            'confidence' => 90,
            'insight' => 'Current market evidence supports testing gift-oriented flower creatives in Yerevan.',
            'evidence_source_ids' => [],
            'metadata' => [],
            'observed_at' => now(),
            'expires_at' => now()->addDays(7),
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
    /** @return array<string,mixed> */
    private function field(string $value, string $reason): array
    {
        return [
            'value' => $value,
            'reason' => $reason,
            'evidence' => ['Current market and product evidence support this test.'],
            'confidence' => 80,
            'verification_level' => 'directional',
            'verification_basis' => ['external_market'],
            'evidence_urls' => [],
            'source_types' => ['market_research'],
            'caveat' => 'Test fixture evidence is directional unless server verification promotes it.',
            'alternative_test' => 'Keep the field broader and compare results.',
        ];
    }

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
                'meta_field_recommendations' => [
                    'campaign_objective' => $this->field('Sales', 'Direct commercial intent'),
                    'buying_type' => $this->field('Auction', 'Standard cold-start delivery'),
                    'conversion_location' => $this->field('Instagram Direct', 'Use message-based ordering path'),
                    'performance_goal' => $this->field('Maximize messaging conversations', 'Commercial conversations first'),
                    'location' => $this->field('Yerevan, Armenia', 'Matches verified market scope'),
                    'age_range' => $this->field('25-44', 'Externally verified demographic profile supports ages 25–44'),
                    'gender' => $this->field('All', 'No strong evidence to narrow by gender'),
                    'languages' => $this->field('Armenian, Russian, English', 'Matches business languages'),
                    'audience_strategy' => $this->field('Advantage+ / broad acquisition', 'Avoid over-narrowing without first-party history'),
                    'detailed_targeting' => $this->field('Flowers; gifts; birthday gifts (verify availability in Meta)', 'Market/product themes only'),
                    'placements' => $this->field('Instagram Feed + Stories', 'Matches real vertical image asset'),
                    'ad_format' => $this->field('Single image', 'Uses selected real Muse asset'),
                    'call_to_action' => $this->field('Send Message', 'Matches Instagram Direct destination'),
                    'budget_delivery' => $this->field('Use supplied daily test budget', 'Never invent budget'),
                    'schedule' => $this->field('3-day controlled test', 'Enough for cold-start comparison'),
                    'creative_asset' => $this->field('Media Library asset '.$assetId, 'Real tenant-owned media'),
                    'copy_angle' => $this->field('Gift-oriented product presentation', 'Matches current market signal'),
                ],
                'experiment_design' => [
                    'hypothesis' => 'Broad/Advantage+ will find qualified gift buyers without historical data.',
                    'control' => 'Broad/Advantage+ audience',
                    'variant' => 'Interest-supported audience',
                    'single_variable' => 'audience strategy',
                    'duration_days' => 3,
                    'primary_success_metric' => 'qualified messaging conversations',
                    'stop_condition' => 'Stop the weaker variant if it spends the allowed test budget without qualified commercial conversations.',
                    'scale_condition' => 'Scale only the variant producing stronger qualified commercial results within the approved budget guardrail.',
                ],
                'evidence' => [
                    'Current external market signal supports gift-oriented flower demand.',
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
