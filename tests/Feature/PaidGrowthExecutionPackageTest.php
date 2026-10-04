<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\BusinessKnowledgeItem;
use App\Models\BusinessProfile;
use App\Models\MetaAdsConnection;
use App\Models\PaidGrowthAdDraft;
use App\Models\PaidGrowthExecutionPackage;
use App\Models\PaidGrowthPlan;
use App\Models\PaidGrowthPlanItem;
use App\Models\PaidGrowthRun;
use App\Models\SocialSourceAsset;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Models\User;
use App\Services\Social\BuildPaidGrowthAdDraft;
use App\Services\Social\BuildPaidGrowthExecutionPackage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

final class PaidGrowthExecutionPackageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('social.openai.api_key', 'test-key');
        config()->set('social.openai.paid_growth.model', 'gpt-5.6');
        config()->set('social.meta_ads.graph_version', 'v24.0');
    }

    public function test_owner_builds_and_approves_paused_instagram_direct_execution_package(): void
    {
        [$user, $tenant, $draft] = $this->approvedDraft(
            name: 'Execution Shop',
            slug: 'execution-shop',
            destination: 'instagram_dm',
        );

        Http::fake([
            'https://api.openai.com/v1/responses' => Http::response(
                $this->copyResponse(
                    primary: 'Choose the verified 51 Red Roses bouquet and message us to order.',
                    headline: '51 Red Roses',
                    description: 'A verified bouquet from our current collection.',
                    cta: 'SEND_MESSAGE',
                ),
                200,
            ),
        ]);

        $created = $this->actingAs($user)
            ->postJson(
                '/api/v1/tenants/'.$tenant->slug
                .'/paid-growth/ad-drafts/'.$draft->id.'/execution-package',
            )
            ->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.daily_budget_major', '10000.00')
            ->assertJsonPath('data.daily_budget_minor', 1000000)
            ->assertJsonPath('data.campaign_payload.objective', 'OUTCOME_ENGAGEMENT')
            ->assertJsonPath('data.campaign_payload.status', 'PAUSED')
            ->assertJsonPath('data.adset_payload.optimization_goal', 'CONVERSATIONS')
            ->assertJsonPath('data.adset_payload.destination_type', 'INSTAGRAM_DIRECT')
            ->assertJsonPath('data.adset_payload.status', 'PAUSED')
            ->assertJsonPath('data.copy_snapshot.cta', 'SEND_MESSAGE')
            ->assertJsonPath(
                'data.creative_payload.object_story_spec.instagram_user_id',
                'ig-1',
            )
            ->assertJsonMissingPath(
                'data.creative_payload.object_story_spec.instagram_actor_id',
            )
            ->assertJsonPath('data.ad_payload.status', 'PAUSED')
            ->assertJsonPath(
                'data.readiness.execution_package_approved',
                false,
            )
            ->assertJsonPath(
                'data.safety_constraints.meta_write_allowed',
                false,
            )
            ->assertJsonPath(
                'data.safety_constraints.activation_allowed',
                false,
            )
            ->assertJsonPath(
                'data.safety_constraints.real_money_execution_allowed',
                false,
            )
            ->json('data');

        $package = PaidGrowthExecutionPackage::query()
            ->where('tenant_id', $tenant->id)
            ->firstOrFail();

        $payloads = [
            $package->campaign_payload,
            $package->adset_payload,
            $package->creative_payload,
            $package->ad_payload,
            $package->copy_snapshot,
        ];

        $this->actingAs($user)
            ->postJson(
                '/api/v1/tenants/'.$tenant->slug
                .'/paid-growth/execution-packages/'.$package->id.'/approve',
            )
            ->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath(
                'data.readiness.execution_package_approved',
                true,
            )
            ->assertJsonPath(
                'data.readiness.paused_object_creation_ready',
                false,
            )
            ->assertJsonPath(
                'data.readiness.real_money_execution_allowed',
                false,
            );

        $package->refresh();

        $this->assertSame($payloads[0], $package->campaign_payload);
        $this->assertSame($payloads[1], $package->adset_payload);
        $this->assertSame($payloads[2], $package->creative_payload);
        $this->assertSame($payloads[3], $package->ad_payload);
        $this->assertSame($payloads[4], $package->copy_snapshot);
        $this->assertSame($user->id, $package->approved_by_user_id);

        $this->actingAs($user)
            ->postJson(
                '/api/v1/tenants/'.$tenant->slug
                .'/paid-growth/execution-packages/'.$package->id.'/execute',
            )
            ->assertNotFound();
    }

    public function test_website_sales_package_uses_pixel_purchase_promoted_object(): void
    {
        [$user, $tenant, $draft] = $this->approvedDraft(
            name: 'Website Shop',
            slug: 'website-shop',
            destination: 'website',
        );

        Http::fake([
            'https://api.openai.com/v1/responses' => Http::response(
                $this->copyResponse(
                    primary: 'Explore the verified 51 Red Roses bouquet on our website.',
                    headline: '51 Red Roses',
                    description: 'View the verified product online.',
                    cta: 'SHOP_NOW',
                ),
                200,
            ),
        ]);

        $this->actingAs($user)
            ->postJson(
                '/api/v1/tenants/'.$tenant->slug
                .'/paid-growth/ad-drafts/'.$draft->id.'/execution-package',
            )
            ->assertCreated()
            ->assertJsonPath('data.campaign_payload.objective', 'OUTCOME_SALES')
            ->assertJsonPath('data.adset_payload.destination_type', 'WEBSITE')
            ->assertJsonPath(
                'data.adset_payload.optimization_goal',
                'OFFSITE_CONVERSIONS',
            )
            ->assertJsonPath(
                'data.adset_payload.promoted_object.pixel_id',
                'pixel-1',
            )
            ->assertJsonPath(
                'data.adset_payload.promoted_object.custom_event_type',
                'PURCHASE',
            )
            ->assertJsonPath(
                'data.creative_payload.object_story_spec.link_data.link',
                'https://shop.example.test',
            )
            ->assertJsonPath('data.copy_snapshot.cta', 'SHOP_NOW');
    }

    public function test_execution_package_rejects_budget_currency_mismatch(): void
    {
        [$user, $tenant, $draft] = $this->approvedDraft(
            name: 'Currency Shop',
            slug: 'currency-shop',
            destination: 'instagram_dm',
        );

        $draft->forceFill(['currency' => 'USD'])->save();

        Http::fake([
            'https://api.openai.com/v1/responses' => Http::response(
                $this->copyResponse(
                    primary: 'Message us about the verified bouquet.',
                    headline: '51 Red Roses',
                    description: 'Verified product.',
                    cta: 'SEND_MESSAGE',
                ),
                200,
            ),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            'Paid Growth budget currency must match the selected Meta ad account currency.',
        );

        app(BuildPaidGrowthExecutionPackage::class)
            ->build($tenant, $draft, $user);
    }

    public function test_execution_package_creation_is_tenant_isolated(): void
    {
        [, $firstTenant, $firstDraft] = $this->approvedDraft(
            name: 'First Exec',
            slug: 'first-exec',
            destination: 'instagram_dm',
        );
        [$secondUser, $secondTenant] = $this->approvedDraft(
            name: 'Second Exec',
            slug: 'second-exec',
            destination: 'instagram_dm',
        );

        $this->actingAs($secondUser)
            ->postJson(
                '/api/v1/tenants/'.$secondTenant->slug
                .'/paid-growth/ad-drafts/'.$firstDraft->id.'/execution-package',
            )
            ->assertNotFound();

        $this->assertSame(
            0,
            PaidGrowthExecutionPackage::query()
                ->where('tenant_id', $firstTenant->id)
                ->count(),
        );
    }

    /**
     * @return array{0:User,1:Tenant,2:PaidGrowthAdDraft}
     */
    private function approvedDraft(
        string $name,
        string $slug,
        string $destination,
    ): array {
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

        TenantSetting::query()->create([
            'tenant_id' => $tenant->id,
            'autopilot_enabled' => false,
            'publishing_enabled' => false,
            'approval_mode' => 'approval_required',
        ]);

        BusinessProfile::query()->create([
            'tenant_id' => $tenant->id,
            'business_name' => $name,
            'industry' => 'Flower shop',
            'description' => 'Flower retailer and delivery business.',
            'website' => 'https://shop.example.test',
            'city' => 'Yerevan',
            'languages' => ['hy', 'ru', 'en'],
            'goals' => ['orders', 'revenue'],
            'brand_tone' => 'Warm, premium and clear.',
            'ai_instructions' => 'Use only verified products.',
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

        $asset = SocialSourceAsset::query()->create([
            'tenant_id' => $tenant->id,
            'status' => 'active',
            'ai_enabled' => true,
            'asset_type' => 'image',
            'source_type' => 'upload',
            'disk' => 'local',
            'path' => 'tests/execution-red-roses.jpg',
            'original_name' => 'execution-red-roses.jpg',
            'mime_type' => 'image/jpeg',
            'bytes' => 1000,
            'width' => 1080,
            'height' => 1350,
            'orientation' => 'vertical',
            'title' => '51 Red Roses',
            'alt_text' => 'Real tenant-owned red roses.',
            'tags' => ['red roses'],
            'metadata' => [
                'image_profile' => [
                    'profile_version' => 2,
                    'summary' => 'Real red roses product image.',
                    'confidence' => 'high',
                ],
            ],
        ]);

        MetaAdsConnection::query()->create([
            'tenant_id' => $tenant->id,
            'status' => 'active',
            'meta_user_id' => 'meta-user-'.$tenant->id,
            'meta_user_name' => 'Meta Owner',
            'access_token' => 'encrypted-test-token-'.$tenant->id,
            'permissions' => [
                'ads_management' => 'granted',
                'ads_read' => 'granted',
            ],
            'available_ad_accounts' => [[
                'id' => 'act_100'.$tenant->id,
                'account_id' => '100'.$tenant->id,
                'name' => 'Tenant Ads',
                'currency' => 'AMD',
                'timezone_name' => 'Asia/Yerevan',
            ]],
            'selected_ad_account_id' => 'act_100'.$tenant->id,
            'selected_ad_account_name' => 'Tenant Ads',
            'selected_ad_account_currency' => 'AMD',
            'selected_ad_account_timezone' => 'Asia/Yerevan',
            'selected_ad_account_status' => 1,
            'available_pages' => [[
                'id' => 'page-1',
                'name' => 'Tenant Page',
                'tasks' => ['ADVERTISE', 'MANAGE'],
                'can_advertise' => true,
                'instagram_actor' => [
                    'id' => 'ig-1',
                    'username' => 'tenant_shop',
                ],
            ]],
            'selected_page_id' => 'page-1',
            'selected_page_name' => 'Tenant Page',
            'selected_instagram_actor_id' => 'ig-1',
            'selected_instagram_username' => 'tenant_shop',
            'available_pixels' => [[
                'id' => 'pixel-1',
                'name' => 'Tenant Pixel',
                'last_fired_time' => now()->toIso8601String(),
            ]],
            'selected_pixel_id' => 'pixel-1',
            'selected_pixel_name' => 'Tenant Pixel',
            'asset_capabilities' => [
                'page_actor_ready' => true,
                'instagram_actor_ready' => true,
                'pixel_ready' => true,
                'execution_allowed' => false,
            ],
            'capabilities' => [
                'required_permissions_ready' => true,
                'account_selected' => true,
                'execution_allowed' => false,
            ],
            'connected_at' => now(),
            'last_verified_at' => now(),
            'assets_last_verified_at' => now(),
        ]);

        $run = PaidGrowthRun::query()->create([
            'tenant_id' => $tenant->id,
            'status' => 'completed',
            'trigger' => 'test',
            'request' => ['execution_mode' => 'planning_only'],
            'result' => ['items' => 1],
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
            'suggested_daily_test_budget' => 10000,
            'max_daily_budget_guardrail' => 10000,
            'confidence' => 90,
            'summary' => 'Controlled paid growth test.',
            'rules' => [
                'real_money_execution_allowed' => false,
                'human_approval_required' => true,
            ],
            'planned_at' => now(),
        ]);

        $item = PaidGrowthPlanItem::query()->create([
            'tenant_id' => $tenant->id,
            'paid_growth_plan_id' => $plan->id,
            'sequence' => 1,
            'revenue_opportunity_id' => 'rev-red-roses',
            'product_key' => '51_red_roses',
            'product_name' => '51 Red Roses',
            'commercial_goal' => 'direct_order',
            'primary_kpi' => 'orders',
            'audience_type' => 'broad_acquisition',
            'audience_hypothesis' => 'Broad gift buyers in Yerevan.',
            'audience_constraints' => [
                'commercial_segment_only' => true,
                'sensitive_traits_forbidden' => true,
                'named_person_targeting_forbidden' => true,
                'requirements' => [
                    'external_capability_required' => false,
                    'capability' => null,
                ],
                'geography' => [
                    'country' => 'AM',
                    'region' => 'Yerevan',
                    'city' => 'Yerevan',
                ],
                'exclusions' => [],
                'ad_director' => [
                    'agent' => 'ad_director',
                    'decision' => 'test',
                    'director_score' => 82,
                    'reason' => 'Controlled test is approved by Ad Director.',
                    'required_actions' => [],
                    'gate' => [
                        'ad_draft_allowed' => true,
                        'exploit_allowed' => false,
                        'execution_package_allowed' => true,
                        'real_money_activation_allowed' => false,
                    ],
                ],
            ],
            'creative_asset_ids' => [$asset->id],
            'creative_direction' => 'Use the real 51 Red Roses image.',
            'destination' => $destination,
            'optimization_goal' => $destination === 'instagram_dm'
                ? 'messaging_conversation'
                : 'purchase',
            'suggested_daily_budget' => 10000,
            'budget_share_percent' => 100,
            'priority_score' => 92,
            'confidence' => 90,
            'readiness' => 'planning_only',
            'evidence' => ['Verified product and real source image.'],
            'assumptions' => [],
            'safety_constraints' => [
                'requires_human_approval' => true,
                'real_money_execution_allowed' => false,
            ],
        ]);

        $draft = app(BuildPaidGrowthAdDraft::class)
            ->build($tenant, $item, $user);

        $this->actingAs($user)
            ->postJson(
                '/api/v1/tenants/'.$tenant->slug
                .'/paid-growth/ad-drafts/'.$draft->id.'/approve',
            )
            ->assertOk()
            ->assertJsonPath('data.readiness.execution_build_ready', true);

        return [$user, $tenant, $draft->refresh()];
    }

    private function copyResponse(
        string $primary,
        string $headline,
        string $description,
        string $cta,
    ): array {
        return [
            'status' => 'completed',
            'output' => [[
                'type' => 'message',
                'role' => 'assistant',
                'content' => [[
                    'type' => 'output_text',
                    'text' => json_encode([
                        'primary_text' => $primary,
                        'headline' => $headline,
                        'description' => $description,
                        'cta' => $cta,
                        'proof_points' => ['Verified product snapshot.'],
                        'claims_guardrail_notes' => [
                            'No invented price or discount.',
                        ],
                    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                    'annotations' => [],
                ]],
            ]],
        ];
    }
}
