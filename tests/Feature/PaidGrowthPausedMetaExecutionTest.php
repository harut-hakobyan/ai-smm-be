<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\MetaAdsConnection;
use App\Models\PaidGrowthAdDraft;
use App\Models\PaidGrowthExecutionPackage;
use App\Models\PaidGrowthMetaExecution;
use App\Models\PaidGrowthPlan;
use App\Models\PaidGrowthPlanItem;
use App\Models\PaidGrowthRun;
use App\Models\SocialSourceAsset;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class PaidGrowthPausedMetaExecutionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config()->set(
            'social.meta_ads.graph_base_url',
            'https://graph.facebook.com',
        );
        config()->set('social.meta_ads.graph_version', 'v24.0');
    }

    public function test_server_flag_off_blocks_execution_without_any_meta_call(): void
    {
        [$user, $tenant, $package] = $this->fixture('Flag Shop', 'flag-shop');

        config()->set('social.openai.paid_growth.execution_enabled', false);
        Http::fake();

        $this->actingAs($user)
            ->postJson(
                '/api/v1/tenants/'.$tenant->slug
                .'/paid-growth/execution-packages/'.$package->id.'/create-paused',
            )
            ->assertUnprocessable()
            ->assertJsonPath(
                'message',
                'Paid Growth Meta execution is disabled by the server safety flag.',
            );

        Http::assertNothingSent();
        $this->assertSame(0, PaidGrowthMetaExecution::query()->count());
    }

    public function test_approved_package_creates_only_paused_meta_objects_and_is_idempotent(): void
    {
        [$user, $tenant, $package] = $this->fixture('Paused Shop', 'paused-shop');

        config()->set('social.openai.paid_growth.execution_enabled', true);

        Http::fake(fn (HttpRequest $request) =>
            $this->successMetaResponse($request)
        );

        $response = $this->actingAs($user)
            ->postJson(
                '/api/v1/tenants/'.$tenant->slug
                .'/paid-growth/execution-packages/'.$package->id.'/create-paused',
            )
            ->assertCreated()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.image_hash', 'image-hash-1')
            ->assertJsonPath('data.campaign_id', 'campaign-1')
            ->assertJsonPath('data.adset_id', 'adset-1')
            ->assertJsonPath('data.creative_id', 'creative-1')
            ->assertJsonPath('data.ad_id', 'ad-1')
            ->assertJsonPath('data.remote_statuses.campaign.status', 'PAUSED')
            ->assertJsonPath('data.remote_statuses.adset.status', 'PAUSED')
            ->assertJsonPath('data.remote_statuses.ad.status', 'PAUSED')
            ->assertJsonPath('data.activation_allowed', false)
            ->assertJsonPath('data.real_money_execution_allowed', false);

        $execution = PaidGrowthMetaExecution::query()->firstOrFail();

        $this->assertSame('completed', $execution->status);
        $this->assertSame('campaign-1', $execution->campaign_id);
        $this->assertSame('adset-1', $execution->adset_id);
        $this->assertSame('creative-1', $execution->creative_id);
        $this->assertSame('ad-1', $execution->ad_id);

        $sentBeforeRetry = count(Http::recorded());

        $this->actingAs($user)
            ->postJson(
                '/api/v1/tenants/'.$tenant->slug
                .'/paid-growth/execution-packages/'.$package->id.'/create-paused',
            )
            ->assertOk()
            ->assertJsonPath('data.uuid', $execution->uuid)
            ->assertJsonPath('data.status', 'completed');

        $this->assertCount($sentBeforeRetry, Http::recorded());
        $this->assertSame(1, PaidGrowthMetaExecution::query()->count());

        Http::assertSent(function (HttpRequest $request): bool {
            if (! str_contains($request->url(), '/campaigns')) {
                return false;
            }

            return $request->method() === 'POST'
                && ($request->data()['status'] ?? null) === 'PAUSED';
        });

        Http::assertSent(function (HttpRequest $request): bool {
            if (! str_contains($request->url(), '/adsets')) {
                return false;
            }

            return $request->method() === 'POST'
                && ($request->data()['status'] ?? null) === 'PAUSED'
                && ($request->data()['campaign_id'] ?? null) === 'campaign-1';
        });

        Http::assertSent(function (HttpRequest $request): bool {
            if (! str_contains($request->url(), '/ads')) {
                return false;
            }

            return $request->method() === 'POST'
                && ($request->data()['status'] ?? null) === 'PAUSED'
                && ($request->data()['adset_id'] ?? null) === 'adset-1';
        });

        $this->actingAs($user)
            ->postJson(
                '/api/v1/tenants/'.$tenant->slug
                .'/paid-growth/meta-executions/'.$execution->id.'/activate',
            )
            ->assertNotFound();
    }

    public function test_partial_failure_preserves_remote_ids_and_retry_does_not_duplicate_campaign(): void
    {
        [$user, $tenant, $package] = $this->fixture('Resume Shop', 'resume-shop');

        config()->set('social.openai.paid_growth.execution_enabled', true);

        $adsetAttempts = 0;
        $campaignCreates = 0;

        Http::fake(function (HttpRequest $request) use (
            &$adsetAttempts,
            &$campaignCreates,
        ) {
            $url = $request->url();

            if (str_contains($url, '/adimages')) {
                return Http::response([
                    'images' => [
                        'source.jpg' => ['hash' => 'image-hash-1'],
                    ],
                ], 200);
            }

            if (str_contains($url, '/campaigns')) {
                $campaignCreates++;

                return Http::response(['id' => 'campaign-1'], 200);
            }

            if (str_contains($url, '/adsets')) {
                $adsetAttempts++;

                if ($adsetAttempts === 1) {
                    return Http::response([
                        'error' => [
                            'code' => 100,
                            'message' => 'Temporary ad set test failure',
                        ],
                    ], 400);
                }

                return Http::response(['id' => 'adset-1'], 200);
            }

            if (str_contains($url, '/adcreatives')) {
                return Http::response(['id' => 'creative-1'], 200);
            }

            if (preg_match('~/act_[^/]+/ads$~', parse_url($url, PHP_URL_PATH) ?: '') === 1) {
                return Http::response(['id' => 'ad-1'], 200);
            }

            if (preg_match('~/(campaign-1|adset-1|ad-1)$~', parse_url($url, PHP_URL_PATH) ?: '') === 1) {
                return Http::response([
                    'status' => 'PAUSED',
                    'effective_status' => 'PAUSED',
                ], 200);
            }

            return Http::response([
                'error' => ['message' => 'Unexpected test request '.$url],
            ], 400);
        });

        $this->actingAs($user)
            ->postJson(
                '/api/v1/tenants/'.$tenant->slug
                .'/paid-growth/execution-packages/'.$package->id.'/create-paused',
            )
            ->assertUnprocessable()
            ->assertJsonPath(
                'message',
                'Meta ad set creation failed (HTTP 400 / 100 / Temporary ad set test failure).',
            );

        $execution = PaidGrowthMetaExecution::query()->firstOrFail();

        $this->assertSame('failed', $execution->status);
        $this->assertSame('campaign-1', $execution->campaign_id);
        $this->assertNull($execution->adset_id);
        $this->assertSame(1, $campaignCreates);

        $this->actingAs($user)
            ->postJson(
                '/api/v1/tenants/'.$tenant->slug
                .'/paid-growth/execution-packages/'.$package->id.'/create-paused',
            )
            ->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.campaign_id', 'campaign-1')
            ->assertJsonPath('data.adset_id', 'adset-1');

        $this->assertSame(1, $campaignCreates);
        $this->assertSame(2, $adsetAttempts);
    }

    public function test_non_paused_remote_status_triggers_emergency_pause(): void
    {
        [$user, $tenant, $package] = $this->fixture('Emergency Shop', 'emergency-shop');

        config()->set('social.openai.paid_growth.execution_enabled', true);

        $campaignStatusChecks = 0;
        $emergencyPauseCalls = 0;

        Http::fake(function (HttpRequest $request) use (
            &$campaignStatusChecks,
            &$emergencyPauseCalls,
        ) {
            $url = $request->url();
            $path = parse_url($url, PHP_URL_PATH) ?: '';

            if (str_contains($url, '/adimages')) {
                return Http::response([
                    'images' => [
                        'source.jpg' => ['hash' => 'image-hash-1'],
                    ],
                ], 200);
            }
            if (str_contains($url, '/campaigns')) {
                return Http::response(['id' => 'campaign-1'], 200);
            }
            if (str_contains($url, '/adsets')) {
                return Http::response(['id' => 'adset-1'], 200);
            }
            if (str_contains($url, '/adcreatives')) {
                return Http::response(['id' => 'creative-1'], 200);
            }
            if (preg_match('~/act_[^/]+/ads$~', $path) === 1) {
                return Http::response(['id' => 'ad-1'], 200);
            }

            if (str_ends_with($path, '/campaign-1')) {
                if ($request->method() === 'POST') {
                    $emergencyPauseCalls++;

                    return Http::response(['success' => true], 200);
                }

                $campaignStatusChecks++;

                return Http::response([
                    'status' => $campaignStatusChecks === 1 ? 'ACTIVE' : 'PAUSED',
                    'effective_status' => $campaignStatusChecks === 1
                        ? 'ACTIVE'
                        : 'PAUSED',
                ], 200);
            }

            if (preg_match('~/(adset-1|ad-1)$~', $path) === 1) {
                return Http::response([
                    'status' => 'PAUSED',
                    'effective_status' => 'PAUSED',
                ], 200);
            }

            return Http::response([
                'error' => ['message' => 'Unexpected test request '.$url],
            ], 400);
        });

        $this->actingAs($user)
            ->postJson(
                '/api/v1/tenants/'.$tenant->slug
                .'/paid-growth/execution-packages/'.$package->id.'/create-paused',
            )
            ->assertCreated()
            ->assertJsonPath(
                'data.remote_statuses.campaign.emergency_pause_applied',
                true,
            )
            ->assertJsonPath('data.remote_statuses.campaign.status', 'PAUSED');

        $this->assertSame(1, $emergencyPauseCalls);
    }

    /**
     * @return array{0:User,1:Tenant,2:PaidGrowthExecutionPackage}
     */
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

        $asset = SocialSourceAsset::query()->create([
            'tenant_id' => $tenant->id,
            'status' => 'active',
            'ai_enabled' => true,
            'asset_type' => 'image',
            'source_type' => 'upload',
            'disk' => 'local',
            'path' => 'tenants/'.$tenant->id.'/source-assets/source.jpg',
            'original_name' => 'source.jpg',
            'mime_type' => 'image/jpeg',
            'bytes' => 1000,
            'width' => 1080,
            'height' => 1350,
            'orientation' => 'vertical',
            'title' => '51 Red Roses',
            'metadata' => [],
        ]);

        Storage::disk('local')->put(
            $asset->path,
            'verified-real-image-bytes',
        );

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
            'selected_ad_account_id' => 'act_100'.$tenant->id,
            'selected_ad_account_name' => 'Tenant Ads',
            'selected_ad_account_currency' => 'AMD',
            'selected_ad_account_timezone' => 'Asia/Yerevan',
            'selected_ad_account_status' => 1,
            'selected_page_id' => 'page-1',
            'selected_page_name' => 'Tenant Page',
            'selected_instagram_actor_id' => 'ig-1',
            'selected_instagram_username' => 'tenant_shop',
            'selected_pixel_id' => null,
            'selected_pixel_name' => null,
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
            'product_key' => '51_red_roses',
            'product_name' => '51 Red Roses',
            'commercial_goal' => 'direct_order',
            'primary_kpi' => 'orders',
            'audience_type' => 'broad_acquisition',
            'audience_hypothesis' => 'Broad gift buyers in Armenia.',
            'audience_constraints' => [
                'commercial_segment_only' => true,
                'sensitive_traits_forbidden' => true,
                'named_person_targeting_forbidden' => true,
                'geography' => ['country' => 'AM'],
                'exclusions' => [],
            ],
            'creative_asset_ids' => [$asset->id],
            'creative_direction' => 'Use the verified real image.',
            'destination' => 'instagram_dm',
            'optimization_goal' => 'messaging_conversation',
            'suggested_daily_budget' => 10000,
            'budget_share_percent' => 100,
            'priority_score' => 90,
            'confidence' => 90,
            'readiness' => 'planning_only',
            'evidence' => [],
            'assumptions' => [],
            'safety_constraints' => [
                'real_money_execution_allowed' => false,
            ],
        ]);

        $draft = PaidGrowthAdDraft::query()->create([
            'tenant_id' => $tenant->id,
            'paid_growth_plan_id' => $plan->id,
            'paid_growth_plan_item_id' => $item->id,
            'created_by_user_id' => $user->id,
            'status' => 'approved',
            'version' => 1,
            'objective_intent' => 'messages',
            'destination' => 'instagram_dm',
            'currency' => 'AMD',
            'daily_budget' => 10000,
            'selected_ad_account_id' => 'act_100'.$tenant->id,
            'commercial_snapshot' => [
                'product_name' => '51 Red Roses',
            ],
            'targeting_snapshot' => [
                'audience_type' => 'broad_acquisition',
                'geography' => ['country' => 'AM'],
            ],
            'creative_snapshot' => [
                'source_asset_ids' => [$asset->id],
                'real_media_only' => true,
            ],
            'meta_payload_preview' => [],
            'readiness' => [
                'execution_build_ready' => true,
                'human_approval' => true,
            ],
            'safety_constraints' => [
                'real_money_execution_allowed' => false,
            ],
            'approved_by_user_id' => $user->id,
            'approved_at' => now(),
            'expires_at' => now()->addDays(7),
        ]);

        $package = PaidGrowthExecutionPackage::query()->create([
            'tenant_id' => $tenant->id,
            'paid_growth_ad_draft_id' => $draft->id,
            'created_by_user_id' => $user->id,
            'status' => 'approved',
            'version' => 1,
            'graph_version' => 'v24.0',
            'ad_account_id' => 'act_100'.$tenant->id,
            'page_id' => 'page-1',
            'instagram_actor_id' => 'ig-1',
            'pixel_id' => null,
            'currency' => 'AMD',
            'daily_budget_major' => 10000,
            'daily_budget_minor' => 1000000,
            'copy_snapshot' => [
                'primary_text' => 'Message us about 51 Red Roses.',
                'headline' => '51 Red Roses',
                'description' => 'Verified product.',
                'cta' => 'SEND_MESSAGE',
            ],
            'campaign_payload' => [
                'name' => 'AI SMM | 51 Red Roses',
                'objective' => 'OUTCOME_ENGAGEMENT',
                'buying_type' => 'AUCTION',
                'special_ad_categories' => [],
                'status' => 'PAUSED',
            ],
            'adset_payload' => [
                'name' => 'AI SMM | Audience',
                'campaign_id' => '{{campaign_id}}',
                'daily_budget' => 1000000,
                'billing_event' => 'IMPRESSIONS',
                'bid_strategy' => 'LOWEST_COST_WITHOUT_CAP',
                'optimization_goal' => 'CONVERSATIONS',
                'destination_type' => 'INSTAGRAM_DIRECT',
                'targeting' => [
                    'geo_locations' => [
                        'countries' => ['AM'],
                    ],
                    'publisher_platforms' => ['instagram'],
                ],
                'status' => 'PAUSED',
            ],
            'creative_payload' => [
                'name' => 'AI SMM | Creative',
                'object_story_spec' => [
                    'page_id' => 'page-1',
                    'instagram_user_id' => 'ig-1',
                    'link_data' => [
                        'message' => 'Message us about 51 Red Roses.',
                        'name' => '51 Red Roses',
                        'description' => 'Verified product.',
                        'image_hash' => '{{image_hash}}',
                        'link' => 'https://www.instagram.com/tenant_shop/',
                        'call_to_action' => [
                            'type' => 'SEND_MESSAGE',
                        ],
                    ],
                ],
            ],
            'ad_payload' => [
                'name' => 'AI SMM | Ad',
                'adset_id' => '{{adset_id}}',
                'creative' => [
                    'creative_id' => '{{creative_id}}',
                ],
                'status' => 'PAUSED',
            ],
            'readiness' => [
                'execution_package_approved' => true,
                'activation_allowed' => false,
                'real_money_execution_allowed' => false,
            ],
            'safety_constraints' => [
                'all_remote_objects_must_start_paused' => true,
                'activation_allowed' => false,
                'real_money_execution_allowed' => false,
                'meta_write_allowed' => false,
            ],
            'approved_by_user_id' => $user->id,
            'approved_at' => now(),
            'expires_at' => now()->addDays(7),
        ]);

        return [$user, $tenant, $package];
    }

    private function successMetaResponse(HttpRequest $request)
    {
        $url = $request->url();
        $path = parse_url($url, PHP_URL_PATH) ?: '';

        if (str_contains($url, '/adimages')) {
            return Http::response([
                'images' => [
                    'source.jpg' => ['hash' => 'image-hash-1'],
                ],
            ], 200);
        }
        if (str_contains($url, '/campaigns')) {
            return Http::response(['id' => 'campaign-1'], 200);
        }
        if (str_contains($url, '/adsets')) {
            return Http::response(['id' => 'adset-1'], 200);
        }
        if (str_contains($url, '/adcreatives')) {
            return Http::response(['id' => 'creative-1'], 200);
        }
        if (preg_match('~/act_[^/]+/ads$~', $path) === 1) {
            return Http::response(['id' => 'ad-1'], 200);
        }
        if (preg_match('~/(campaign-1|adset-1|ad-1)$~', $path) === 1) {
            return Http::response([
                'status' => 'PAUSED',
                'effective_status' => 'PAUSED',
            ], 200);
        }

        return Http::response([
            'error' => ['message' => 'Unexpected test request '.$url],
        ], 400);
    }
}
