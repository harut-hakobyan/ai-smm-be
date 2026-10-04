<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\BusinessKnowledgeItem;
use App\Models\MetaAdsConnection;
use App\Models\PaidGrowthAdDraft;
use App\Models\PaidGrowthPlan;
use App\Models\PaidGrowthPlanItem;
use App\Models\PaidGrowthRun;
use App\Models\SocialSourceAsset;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Models\User;
use App\Services\Social\BuildPaidGrowthAdDraft;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

final class PaidGrowthAdDraftTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_create_and_approve_immutable_ad_draft_without_execution(): void
    {
        [$user, $tenant, $item] = $this->fixture('Draft Shop', 'draft-shop');

        $created = $this->actingAs($user)
            ->postJson(
                '/api/v1/tenants/'.$tenant->slug
                .'/paid-growth/items/'.$item->id.'/ad-draft',
            )
            ->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.product_name', '51 Red Roses')
            ->assertJsonPath('data.readiness.meta_account_verified', true)
            ->assertJsonPath('data.readiness.verified_product', true)
            ->assertJsonPath('data.readiness.real_tenant_media', true)
            ->assertJsonPath('data.readiness.budget_guardrail_ready', true)
            ->assertJsonPath('data.readiness.creative_actor_ready', true)
            ->assertJsonPath('data.readiness.human_approval', false)
            ->assertJsonPath('data.readiness.execution_build_ready', false)
            ->assertJsonPath('data.safety_constraints.real_money_execution_allowed', false)
            ->json('data');

        $draft = PaidGrowthAdDraft::query()
            ->where('tenant_id', $tenant->id)
            ->firstOrFail();

        $commercialSnapshot = $draft->commercial_snapshot;
        $targetingSnapshot = $draft->targeting_snapshot;
        $creativeSnapshot = $draft->creative_snapshot;
        $metaPreview = $draft->meta_payload_preview;

        $this->actingAs($user)
            ->postJson(
                '/api/v1/tenants/'.$tenant->slug
                .'/paid-growth/ad-drafts/'.$draft->id.'/approve',
            )
            ->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.readiness.human_approval', true)
            ->assertJsonPath('data.readiness.approval_locked', true)
            ->assertJsonPath('data.readiness.execution_build_ready', true)
            ->assertJsonPath('data.safety_constraints.real_money_execution_allowed', false);

        $draft->refresh();

        $this->assertSame($commercialSnapshot, $draft->commercial_snapshot);
        $this->assertSame($targetingSnapshot, $draft->targeting_snapshot);
        $this->assertSame($creativeSnapshot, $draft->creative_snapshot);
        $this->assertSame($metaPreview, $draft->meta_payload_preview);
        $this->assertNotNull($draft->approved_at);
        $this->assertSame($user->id, $draft->approved_by_user_id);

        $this->actingAs($user)
            ->postJson(
                '/api/v1/tenants/'.$tenant->slug
                .'/paid-growth/ad-drafts/'.$draft->id.'/execute',
            )
            ->assertNotFound();
    }

    public function test_approved_draft_can_be_rejected_with_reason_without_mutating_snapshot(): void
    {
        [$user, $tenant, $item] = $this->fixture('Reject Shop', 'reject-shop');

        $draft = app(BuildPaidGrowthAdDraft::class)
            ->build($tenant, $item, $user);

        $snapshot = $draft->commercial_snapshot;

        $this->actingAs($user)
            ->postJson(
                '/api/v1/tenants/'.$tenant->slug
                .'/paid-growth/ad-drafts/'.$draft->id.'/approve',
            )
            ->assertOk();

        $this->actingAs($user)
            ->postJson(
                '/api/v1/tenants/'.$tenant->slug
                .'/paid-growth/ad-drafts/'.$draft->id.'/reject',
                ['reason' => 'Use a different creative angle before paid testing.'],
            )
            ->assertOk()
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath(
                'data.rejection_reason',
                'Use a different creative angle before paid testing.',
            )
            ->assertJsonPath('data.readiness.human_approval', false)
            ->assertJsonPath('data.readiness.execution_build_ready', false);

        $draft->refresh();

        $this->assertSame($snapshot, $draft->commercial_snapshot);
        $this->assertNull($draft->approved_by_user_id);
        $this->assertNotNull($draft->rejected_at);
    }

    public function test_server_rejects_draft_when_item_budget_exceeds_plan_guardrail(): void
    {
        [$user, $tenant, $item] = $this->fixture('Budget Shop', 'budget-shop');

        $item->forceFill([
            'suggested_daily_budget' => 12000,
        ])->save();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            'Paid Growth item budget exceeds the approved plan guardrail.',
        );

        app(BuildPaidGrowthAdDraft::class)
            ->build($tenant, $item, $user);
    }

    public function test_ad_director_research_decision_blocks_new_ad_draft(): void
    {
        [$user, $tenant, $item] = $this->fixture('Director Block Shop', 'director-block-shop');

        $constraints = is_array($item->audience_constraints)
            ? $item->audience_constraints
            : [];
        $constraints['ad_director'] = [
            'agent' => 'ad_director',
            'decision' => 'research',
            'director_score' => 48,
            'reason' => 'Resolve contradictory evidence before paid testing.',
            'required_actions' => ['Resolve contradictory evidence.'],
            'gate' => [
                'ad_draft_allowed' => false,
                'exploit_allowed' => false,
                'execution_package_allowed' => false,
                'real_money_activation_allowed' => false,
            ],
        ];
        $item->forceFill(['audience_constraints' => $constraints])->save();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            'Ad Director does not allow a new ad draft for this plan item.',
        );

        app(BuildPaidGrowthAdDraft::class)
            ->build($tenant, $item, $user);
    }

    public function test_ad_draft_creation_is_tenant_isolated(): void
    {
        [, $firstTenant, $firstItem] = $this->fixture('First Draft', 'first-draft');
        [$secondUser, $secondTenant] = $this->fixture('Second Draft', 'second-draft');

        $this->actingAs($secondUser)
            ->postJson(
                '/api/v1/tenants/'.$secondTenant->slug
                .'/paid-growth/items/'.$firstItem->id.'/ad-draft',
            )
            ->assertNotFound();

        $this->assertSame(
            0,
            PaidGrowthAdDraft::query()
                ->where('tenant_id', $firstTenant->id)
                ->count(),
        );
    }

    /** @return array{0:User,1:Tenant,2:PaidGrowthPlanItem} */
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

        TenantSetting::query()->create([
            'tenant_id' => $tenant->id,
            'autopilot_enabled' => false,
            'publishing_enabled' => false,
            'approval_mode' => 'approval_required',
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
            'path' => 'tests/paid-growth-red-roses.jpg',
            'original_name' => 'paid-growth-red-roses.jpg',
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
            'meta_user_id' => 'meta-'.$tenant->id,
            'meta_user_name' => 'Meta Owner',
            'access_token' => 'encrypted-by-cast-token-'.$tenant->id,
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
                'id' => 'page-'.$tenant->id,
                'name' => 'Tenant Page',
                'tasks' => ['ADVERTISE', 'MANAGE'],
                'can_advertise' => true,
                'instagram_actor' => [
                    'id' => 'ig-'.$tenant->id,
                    'username' => 'tenant_ig_'.$tenant->id,
                ],
            ]],
            'selected_page_id' => 'page-'.$tenant->id,
            'selected_page_name' => 'Tenant Page',
            'selected_instagram_actor_id' => 'ig-'.$tenant->id,
            'selected_instagram_username' => 'tenant_ig_'.$tenant->id,
            'asset_capabilities' => [
                'page_actor_ready' => true,
                'instagram_actor_ready' => true,
                'pixel_ready' => false,
                'execution_allowed' => false,
            ],
            'capabilities' => [
                'required_permissions_ready' => true,
                'account_selected' => true,
                'execution_allowed' => false,
            ],
            'connected_at' => now(),
            'last_verified_at' => now(),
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
            'destination' => 'instagram_dm',
            'optimization_goal' => 'messaging_conversation',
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

        return [$user, $tenant, $item];
    }
}
