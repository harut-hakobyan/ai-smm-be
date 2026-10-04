<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\BusinessKnowledgeItem;
use App\Models\BusinessProfile;
use App\Models\MarketOpportunity;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Models\User;
use App\Services\Social\ManageTenantMarketIntelligence;
use App\Services\Social\RefreshTenantMarketIntelligence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class MarketIntelligenceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('social.openai.api_key', 'test-key');
        config()->set('social.openai.market.enabled', true);
        config()->set('social.openai.market.model', 'gpt-5.6');
        config()->set('social.openai.market.min_distinct_sources', 3);
        config()->set('social.openai.market.max_sources', 40);
        config()->set('social.openai.market.lookback_days', 30);
    }

    public function test_market_policy_defaults_to_manual_and_owner_can_update_scope(): void
    {
        [$user, $tenant] = $this->fixture('Policy Shop', 'policy-shop');

        $settings = $tenant->settings()->firstOrFail();

        $this->assertFalse($settings->market_auto_refresh);
        $this->assertSame(24, $settings->market_refresh_interval_hours);

        $this->actingAs($user)
            ->putJson('/api/v1/tenants/'.$tenant->slug.'/settings', [
                'market_auto_refresh' => true,
                'market_refresh_interval_hours' => 12,
                'market_country' => 'am',
                'market_region' => 'Yerevan',
                'market_city' => 'Yerevan',
            ])
            ->assertOk()
            ->assertJsonPath('data.market_country', 'AM')
            ->assertJsonPath('data.market_refresh_interval_hours', 12);

        $status = app(ManageTenantMarketIntelligence::class)->status(
            $tenant->refresh(),
        );

        $this->assertSame('AM', $status['market']['country']);
        $this->assertSame('Yerevan', $status['market']['city']);
    }

    public function test_verified_tenant_product_can_become_ad_ready_from_multi_source_market_evidence(): void
    {
        [, $tenant] = $this->fixture('Muse Flowers', 'muse-flowers');
        $this->verifiedProduct($tenant, '51 Red Roses');

        Http::fake([
            'https://api.openai.com/v1/responses' => Http::response(
                $this->responsePayload('51 Red Roses', true),
                200,
            ),
        ]);

        $result = app(RefreshTenantMarketIntelligence::class)
            ->refresh($tenant, 'test');

        $this->assertSame('refreshed', $result['status']);
        $this->assertSame(3, $result['sources']);
        $this->assertSame(1, $result['opportunities']);

        $opportunity = MarketOpportunity::query()
            ->where('tenant_id', $tenant->id)
            ->firstOrFail();

        $this->assertTrue(
            (bool) ($opportunity->constraints['tenant_product_match'] ?? false),
        );
        $this->assertTrue(
            (bool) ($opportunity->constraints['ad_eligible'] ?? false),
        );
        $this->assertGreaterThanOrEqual(55, (float) $opportunity->opportunity_score);
    }

    public function test_external_market_gap_cannot_become_ad_ready_when_product_is_not_verified(): void
    {
        [, $tenant] = $this->fixture('Muse Safe', 'muse-safe');
        $this->verifiedProduct($tenant, '51 Red Roses');

        Http::fake([
            'https://api.openai.com/v1/responses' => Http::response(
                $this->responsePayload('Peony Bouquet', true),
                200,
            ),
        ]);

        app(RefreshTenantMarketIntelligence::class)
            ->refresh($tenant, 'test');

        $opportunity = MarketOpportunity::query()
            ->where('tenant_id', $tenant->id)
            ->firstOrFail();

        $this->assertFalse(
            (bool) ($opportunity->constraints['tenant_product_match'] ?? true),
        );
        $this->assertFalse(
            (bool) ($opportunity->constraints['ad_eligible'] ?? true),
        );
        $this->assertTrue(
            (bool) ($opportunity->constraints['requires_verified_product'] ?? false),
        );
        $this->assertLessThanOrEqual(35, (float) $opportunity->product_fit_score);
    }

    public function test_market_records_are_tenant_isolated(): void
    {
        [, $first] = $this->fixture('First Tenant', 'first-tenant');
        [, $second] = $this->fixture('Second Tenant', 'second-tenant');

        $this->verifiedProduct($first, '51 Red Roses');

        Http::fake([
            'https://api.openai.com/v1/responses' => Http::response(
                $this->responsePayload('51 Red Roses', true),
                200,
            ),
        ]);

        app(RefreshTenantMarketIntelligence::class)
            ->refresh($first, 'test');

        $this->assertSame(
            1,
            MarketOpportunity::query()
                ->where('tenant_id', $first->id)
                ->count(),
        );
        $this->assertSame(
            0,
            MarketOpportunity::query()
                ->where('tenant_id', $second->id)
                ->count(),
        );

        $secondState = $this->actingAs($this->owner($second))
            ->getJson('/api/v1/tenants/'.$second->slug.'/market-intelligence')
            ->assertOk()
            ->json('data.latest_run');

        $this->assertNull($secondState);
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
            'market_country' => 'AM',
            'market_city' => 'Yerevan',
        ]);

        return [$user, $tenant];
    }

    private function owner(Tenant $tenant): User
    {
        return $tenant->users()->firstOrFail();
    }

    private function verifiedProduct(Tenant $tenant, string $title): void
    {
        BusinessKnowledgeItem::query()->create([
            'tenant_id' => $tenant->id,
            'kind' => 'product',
            'title' => $title,
            'content' => $title.' is a verified tenant product.',
            'language' => 'en',
            'source_type' => 'manual',
            'active' => true,
            'verified_at' => now(),
        ]);
    }

    /** @return array<string,mixed> */
    private function responsePayload(
        string $productName,
        bool $declaredTenantMatch,
    ): array {
        $urls = [
            'https://market-one.example/research/flowers',
            'https://market-two.example/report/gifting',
            'https://market-three.example/guide/roses',
        ];

        $data = [
            'summary' => 'Current public evidence supports a controlled product-demand test.',
            'market_state' => [
                'demand_direction' => 'rising',
                'competition_level' => 'medium',
                'commercial_note' => 'Demand is promising but must be validated against tenant conversions.',
            ],
            'market_demographics' => [
                'verification_level' => 'verified_segment',
                'recommended_age_range' => '25–44',
                'primary_age_bands' => ['25-34', '35-44'],
                'secondary_age_bands' => ['18-24', '45-54'],
                'confidence' => 86,
                'rationale' => 'Three independent public sources converge on ages 25–44 for digital gifting reach and shopping propensity.',
                'source_types' => [
                    'platform_ad_api',
                    'ecommerce_research',
                    'gifting_survey',
                ],
                'evidence_urls' => $urls,
                'caveat' => 'This is external market evidence, not tenant-specific buyer history.',
            ],
            'occasion_forecast' => [[
                'occasion_name' => 'Teacher appreciation gifting',
                'market_scope' => 'Yerevan, Armenia',
                'demand_start_date' => '2026-10-04',
                'peak_date' => '2026-10-05',
                'demand_end_date' => '2026-10-07',
                'product_themes' => ['premium flower bouquet', 'teacher gift bouquet'],
                'buyer_context' => 'Adults purchasing a near-term appreciation gift.',
                'urgency_score' => 92,
                'confidence' => 84,
                'evidence_urls' => $urls,
                'caveat' => 'Timing is a public-market planning window, not guaranteed demand.',
            ]],
            'competitor_ad_observatory' => [[
                'competitor_name' => 'Example Yerevan Florist',
                'platform' => 'instagram',
                'product_theme' => 'premium red rose bouquet',
                'format' => 'reel',
                'hook_theme' => 'Product-first close-up reveal',
                'cta' => 'Message to order',
                'offer_pattern' => 'Premium gifting without a verified discount claim',
                'price_signal' => 'Premium positioning; exact comparable price not established',
                'repetition_signal' => 'repeated',
                'observed_window' => 'Recent public market window',
                'confidence' => 80,
                'evidence_urls' => $urls,
                'caveat' => 'Repeated public creative does not prove profitability.',
            ]],
            'product_audience_matrix' => [[
                'product_theme' => 'premium red rose bouquet',
                'match_terms' => ['red roses', 'rose bouquet'],
                'occasion' => 'romantic and premium gifting',
                'buyer_context' => 'Adults choosing a high-visibility premium floral gift.',
                'age_bands' => ['25-34', '35-44'],
                'channel' => 'instagram',
                'demand_score' => 86,
                'product_fit_score' => 92,
                'purchase_intent_score' => 82,
                'channel_fit_score' => 88,
                'competition_score' => 62,
                'confidence' => 84,
                'evidence_urls' => $urls,
                'caveat' => 'External segment evidence, not tenant-specific conversion history.',
            ]],
            'meta_field_research' => [],
            'signals' => [[
                'signal_type' => 'demand',
                'subject_key' => 'premium_flowers',
                'title' => 'Premium gifting demand',
                'direction' => 'rising',
                'score' => 84,
                'confidence' => 82,
                'insight' => 'Multiple public sources indicate current gifting interest.',
                'evidence_urls' => $urls,
            ]],
            'opportunities' => [[
                'opportunity_type' => 'test_existing',
                'product_name' => $productName,
                'commercial_goal' => 'direct_order',
                'tenant_product_match' => $declaredTenantMatch,
                'product_match_basis' => 'Matched against the supplied verified tenant product list.',
                'demand_score' => 90,
                'competition_score' => 40,
                'product_fit_score' => 90,
                'timing_score' => 85,
                'confidence' => 90,
                'audience_hypothesis' => 'Adults in the service market currently shopping for a premium gift.',
                'offer_hypothesis' => 'Test the verified product without inventing a discount.',
                'creative_hypothesis' => 'Use real tenant-owned product imagery with a purchase-oriented message.',
                'recommended_action' => 'Run a controlled sales-focused test after media verification.',
                'valid_for_days' => 14,
                'evidence_urls' => $urls,
            ]],
            'data_gaps' => [
                'No public evidence proves tenant-specific conversion rate.',
            ],
        ];

        return [
            'status' => 'completed',
            'output' => [
                [
                    'type' => 'web_search_call',
                    'action' => [
                        'type' => 'search',
                        'queries' => [
                            'Yerevan flower demand',
                            'Armenia premium flower gifting',
                        ],
                        'sources' => [
                            ['type' => 'url', 'url' => $urls[0], 'title' => 'Market One'],
                            ['type' => 'url', 'url' => $urls[1], 'title' => 'Market Two'],
                            ['type' => 'url', 'url' => $urls[2], 'title' => 'Market Three'],
                        ],
                    ],
                ],
                [
                    'type' => 'message',
                    'role' => 'assistant',
                    'content' => [[
                        'type' => 'output_text',
                        'text' => json_encode(
                            $data,
                            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
                        ),
                        'annotations' => [],
                    ]],
                ],
            ],
        ];
    }
}
