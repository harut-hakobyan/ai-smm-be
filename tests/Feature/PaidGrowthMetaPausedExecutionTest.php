<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\ExecutePaidGrowthMetaPausedJob;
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
use App\Services\Social\ExecutePaidGrowthMetaPaused;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class PaidGrowthMetaPausedExecutionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('social.meta_ads.graph_base_url', 'https://graph.facebook.com');
        config()->set('social.meta_ads.graph_version', 'v24.0');
        config()->set('social.openai.paid_growth.execution_enabled', true);
        config()->set('social.openai.paid_growth.paused_write_enabled', true);

        Storage::fake('local');
    }

    public function test_owner_can_only_queue_paused_execution_when_both_server_switches_are_on(): void
    {
        [$user, $tenant, $package] = $this->fixture('Queue Meta', 'queue-meta');

        Queue::fake();

        $this->actingAs($user)
            ->postJson(
                '/api/v1/tenants/'.$tenant->slug
                .'/paid-growth/execution-packages/'.$package->id
                .'/create-paused-meta',
            )
            ->assertAccepted()
            ->assertJsonPath('data.status', 'queued')
            ->assertJsonPath('data.mode', 'paused_create')
            ->assertJsonPath(
                'data.safety_snapshot.activation_endpoint_exists',
                false,
            )
            ->assertJsonPath(
                'data.safety_snapshot.real_money_activation_allowed',
                false,
            );

        $execution = PaidGrowthMetaExecution::query()
            ->where('tenant_id', $tenant->id)
            ->firstOrFail();

        $this->assertSame('queued', $execution->status);
        $this->assertSame(
            app(ExecutePaidGrowthMetaPaused::class)->snapshotHash($package),
            $execution->package_snapshot_hash,
        );

        Queue::assertPushed(
            ExecutePaidGrowthMetaPausedJob::class,
            fn (ExecutePaidGrowthMetaPausedJob $job): bool =>
                $job->tenantId === $tenant->id
                && $job->packageId === $package->id
                && $job->executionId === $execution->id,
        );

        $this->actingAs($user)
            ->postJson(
                '/api/v1/tenants/'.$tenant->slug
                .'/paid-growth/meta-executions/'.$execution->id.'/activate',
            )
            ->assertNotFound();
    }

    public function test_completed_package_cannot_create_duplicate_meta_objects(): void
    {
        [$user, $tenant, $package] = $this->fixture('Duplicate Meta', 'duplicate-meta');

        PaidGrowthMetaExecution::query()->create([
            'tenant_id' => $tenant->id,
            'paid_growth_execution_package_id' => $package->id,
            'created_by_user_id' => $user->id,
            'status' => 'completed',
            'mode' => 'paused_create',
            'graph_version' => 'v24.0',
            'ad_account_id' => 'act_123',
            'package_snapshot_hash' => app(
                ExecutePaidGrowthMetaPaused::class,
            )->snapshotHash($package),
            'campaign_id' => 'camp-existing',
            'adset_id' => 'adset-existing',
            'creative_id' => 'creative-existing',
            'ad_id' => 'ad-existing',
            'safety_snapshot' => [
                'activation_allowed' => false,
                'real_money_activation_allowed' => false,
            ],
            'started_at' => now()->subMinute(),
            'completed_at' => now(),
        ]);

        Queue::fake();

        $this->actingAs($user)
            ->postJson(
                '/api/v1/tenants/'.$tenant->slug
                .'/paid-growth/execution-packages/'.$package->id
                .'/create-paused-meta',
            )
            ->assertStatus(409)
            ->assertJsonPath(
                'message',
                'This immutable execution package already created PAUSED Meta objects. Build and approve a new package version before another remote creation.',
            );

        Queue::assertNothingPushed();
        $this->assertSame(
            1,
            PaidGrowthMetaExecution::query()
                ->where('tenant_id', $tenant->id)
                ->where('paid_growth_execution_package_id', $package->id)
                ->count(),
        );
    }

    public function test_server_kill_switch_blocks_meta_write_queueing(): void
    {
        [$user, $tenant, $package] = $this->fixture('Switch Meta', 'switch-meta');

        config()->set('social.openai.paid_growth.paused_write_enabled', false);

        Queue::fake();

        $this->actingAs($user)
            ->postJson(
                '/api/v1/tenants/'.$tenant->slug
                .'/paid-growth/execution-packages/'.$package->id
                .'/create-paused-meta',
            )
            ->assertUnprocessable()
            ->assertJsonPath(
                'message',
                'Meta PAUSED execution is disabled by server safety switches.',
            );

        $this->assertSame(0, PaidGrowthMetaExecution::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_executor_creates_only_paused_meta_objects_after_validate_only_preflights(): void
    {
        [$user, $tenant, $package] = $this->fixture('Run Meta', 'run-meta');

        Http::fake(fn (HttpRequest $request) =>
            $this->metaResponse($request)
        );

        $executor = app(ExecutePaidGrowthMetaPaused::class);

        $execution = PaidGrowthMetaExecution::query()->create([
            'tenant_id' => $tenant->id,
            'paid_growth_execution_package_id' => $package->id,
            'created_by_user_id' => $user->id,
            'status' => 'queued',
            'mode' => 'paused_create',
            'graph_version' => 'v24.0',
            'ad_account_id' => 'act_123',
            'package_snapshot_hash' => $executor->snapshotHash($package),
            'safety_snapshot' => [
                'activation_allowed' => false,
                'real_money_activation_allowed' => false,
            ],
        ]);

        $result = $executor->execute($tenant, $package, $execution);

        $this->assertSame('completed', $result->status);
        $this->assertSame('img-hash-1', $result->image_hash);
        $this->assertSame('camp-1', $result->campaign_id);
        $this->assertSame('adset-1', $result->adset_id);
        $this->assertSame('creative-1', $result->creative_id);
        $this->assertSame('ad-1', $result->ad_id);
        $this->assertTrue(
            (bool) ($result->safety_snapshot['all_remote_delivery_objects_verified_paused'] ?? false),
        );
        $this->assertFalse(
            (bool) ($result->safety_snapshot['activation_allowed'] ?? true),
        );

        $recorded = Http::recorded();

        $validateOnly = collect($recorded)
            ->filter(function (array $pair): bool {
                /** @var HttpRequest $request */
                $request = $pair[0];

                if ($request->method() !== 'POST') {
                    return false;
                }

                $value = $request->data()['execution_options'] ?? null;

                if (is_array($value)) {
                    return in_array('validate_only', $value, true);
                }

                return is_string($value)
                    && str_contains($value, 'validate_only');
            });

        $this->assertCount(4, $validateOnly);

        foreach ($recorded as [$request]) {
            /** @var HttpRequest $request */
            if ($request->method() !== 'POST') {
                continue;
            }

            $url = $request->url();

            if (! str_contains($url, '/campaigns')
                && ! str_contains($url, '/adsets')
                && ! str_contains($url, '/ads')) {
                continue;
            }

            $data = $request->data();
            $executionOptions = $data['execution_options'] ?? null;
            $isValidate = is_array($executionOptions)
                ? in_array('validate_only', $executionOptions, true)
                : is_string($executionOptions)
                    && str_contains($executionOptions, 'validate_only');

            if (! $isValidate) {
                $this->assertSame('PAUSED', $data['status'] ?? null);
            }
        }
    }

    public function test_partial_failure_rolls_back_created_meta_objects_in_reverse_order(): void
    {
        [$user, $tenant, $package] = $this->fixture('Rollback Meta', 'rollback-meta');

        Http::fake(fn (HttpRequest $request) =>
            $this->metaResponse($request, failActualAdCreate: true)
        );

        $executor = app(ExecutePaidGrowthMetaPaused::class);

        $execution = PaidGrowthMetaExecution::query()->create([
            'tenant_id' => $tenant->id,
            'paid_growth_execution_package_id' => $package->id,
            'created_by_user_id' => $user->id,
            'status' => 'queued',
            'mode' => 'paused_create',
            'graph_version' => 'v24.0',
            'ad_account_id' => 'act_123',
            'package_snapshot_hash' => $executor->snapshotHash($package),
            'safety_snapshot' => [
                'activation_allowed' => false,
                'real_money_activation_allowed' => false,
            ],
        ]);

        $result = $executor->execute($tenant, $package, $execution);

        $this->assertSame('rolled_back', $result->status);
        $this->assertSame('camp-1', $result->campaign_id);
        $this->assertSame('adset-1', $result->adset_id);
        $this->assertSame('creative-1', $result->creative_id);
        $this->assertNull($result->ad_id);

        $rollback = $result->rollback ?? [];

        $this->assertFalse((bool) ($rollback['ad']['attempted'] ?? true));
        $this->assertTrue((bool) ($rollback['creative']['success'] ?? false));
        $this->assertTrue((bool) ($rollback['adset']['success'] ?? false));
        $this->assertTrue((bool) ($rollback['campaign']['success'] ?? false));

        $deleteUrls = collect(Http::recorded())
            ->filter(fn (array $pair): bool =>
                $pair[0]->method() === 'DELETE'
            )
            ->map(fn (array $pair): string => $pair[0]->url())
            ->values()
            ->all();

        $this->assertSame([
            'https://graph.facebook.com/v24.0/creative-1',
            'https://graph.facebook.com/v24.0/adset-1',
            'https://graph.facebook.com/v24.0/camp-1',
        ], $deleteUrls);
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
            'path' => 'tests/meta-paused-'.$tenant->id.'.jpg',
            'original_name' => 'red-roses.jpg',
            'mime_type' => 'image/jpeg',
            'bytes' => 1000,
            'width' => 1080,
            'height' => 1350,
            'orientation' => 'vertical',
            'title' => '51 Red Roses',
            'alt_text' => 'Real tenant image.',
            'tags' => ['red roses'],
            'metadata' => [],
        ]);

        Storage::disk('local')->put(
            $asset->path,
            'fake-jpeg-binary',
        );

        MetaAdsConnection::query()->create([
            'tenant_id' => $tenant->id,
            'status' => 'active',
            'meta_user_id' => 'meta-1',
            'meta_user_name' => 'Meta Owner',
            'access_token' => 'secret-meta-token',
            'permissions' => [
                'ads_management' => 'granted',
                'ads_read' => 'granted',
            ],
            'available_ad_accounts' => [[
                'id' => 'act_123',
                'account_id' => '123',
                'name' => 'Tenant Ads',
                'currency' => 'AMD',
            ]],
            'selected_ad_account_id' => 'act_123',
            'selected_ad_account_name' => 'Tenant Ads',
            'selected_ad_account_currency' => 'AMD',
            'selected_ad_account_timezone' => 'Asia/Yerevan',
            'selected_ad_account_status' => 1,
            'selected_page_id' => 'page-1',
            'selected_page_name' => 'Tenant Page',
            'selected_instagram_actor_id' => 'ig-1',
            'selected_instagram_username' => 'tenant_shop',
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
            'product_key' => '51_red_roses',
            'product_name' => '51 Red Roses',
            'commercial_goal' => 'direct_order',
            'primary_kpi' => 'orders',
            'audience_type' => 'broad_acquisition',
            'audience_hypothesis' => 'Broad gift buyers in Yerevan.',
            'audience_constraints' => [
                'commercial_segment_only' => true,
                'geography' => [
                    'country' => 'AM',
                    'region' => 'Yerevan',
                    'city' => 'Yerevan',
                ],
            ],
            'creative_asset_ids' => [$asset->id],
            'creative_direction' => 'Use the real image.',
            'destination' => 'instagram_dm',
            'optimization_goal' => 'messaging_conversation',
            'suggested_daily_budget' => 10000,
            'budget_share_percent' => 100,
            'priority_score' => 90,
            'confidence' => 90,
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
            'objective_intent' => 'messages',
            'destination' => 'instagram_dm',
            'currency' => 'AMD',
            'daily_budget' => 10000,
            'selected_ad_account_id' => 'act_123',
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
                'real_money_execution_allowed' => false,
            ],
            'safety_constraints' => [
                'real_money_execution_allowed' => false,
            ],
            'approved_by_user_id' => $user->id,
            'approved_at' => now(),
            'expires_at' => now()->addDays(7),
        ]);

        return [
            $user,
            $tenant,
            PaidGrowthExecutionPackage::query()->create([
                'tenant_id' => $tenant->id,
                'paid_growth_ad_draft_id' => $draft->id,
                'created_by_user_id' => $user->id,
                'status' => 'approved',
                'version' => 1,
                'graph_version' => 'v24.0',
                'ad_account_id' => 'act_123',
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
                    'name' => 'AI SMM Campaign',
                    'objective' => 'OUTCOME_ENGAGEMENT',
                    'buying_type' => 'AUCTION',
                    'special_ad_categories' => [],
                    'status' => 'PAUSED',
                ],
                'adset_payload' => [
                    'name' => 'AI SMM Ad Set',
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
                    'name' => 'AI SMM Creative',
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
                    'name' => 'AI SMM Ad',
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
                    'meta_write_allowed' => false,
                    'activation_allowed' => false,
                    'real_money_execution_allowed' => false,
                ],
                'approved_by_user_id' => $user->id,
                'approved_at' => now(),
                'expires_at' => now()->addDays(3),
            ]),
        ];
    }

    private function metaResponse(
        HttpRequest $request,
        bool $failActualAdCreate = false,
    ) {
        $url = $request->url();
        $method = $request->method();
        $data = $request->data();

        if ($method === 'POST' && str_contains($url, '/adimages')) {
            return Http::response([
                'images' => [
                    'red-roses.jpg' => [
                        'hash' => 'img-hash-1',
                        'url' => 'https://example.invalid/image.jpg',
                    ],
                ],
            ], 200);
        }

        if ($method === 'DELETE') {
            return Http::response(['success' => true], 200);
        }

        $path = (string) parse_url($url, PHP_URL_PATH);
        $objectId = basename($path);

        if ($method === 'GET'
            && in_array($objectId, ['camp-1', 'adset-1', 'ad-1'], true)) {
            return Http::response([
                'id' => $objectId,
                'status' => 'PAUSED',
                'effective_status' => 'PAUSED',
            ], 200);
        }

        $validate = $this->isValidateOnly($data);

        if ($method === 'POST' && str_contains($url, '/campaigns')) {
            if (($data['status'] ?? null) !== 'PAUSED') {
                return Http::response([
                    'error' => ['code' => 100, 'message' => 'Campaign must be PAUSED'],
                ], 400);
            }

            return $validate
                ? Http::response(['success' => true], 200)
                : Http::response(['id' => 'camp-1'], 200);
        }

        if ($method === 'POST' && str_contains($url, '/adsets')) {
            if (($data['status'] ?? null) !== 'PAUSED') {
                return Http::response([
                    'error' => ['code' => 100, 'message' => 'Ad set must be PAUSED'],
                ], 400);
            }

            return $validate
                ? Http::response(['success' => true], 200)
                : Http::response(['id' => 'adset-1'], 200);
        }

        if ($method === 'POST' && str_contains($url, '/adcreatives')) {
            return $validate
                ? Http::response(['success' => true], 200)
                : Http::response(['id' => 'creative-1'], 200);
        }

        if ($method === 'POST' && str_contains($url, '/ads')) {
            if (($data['status'] ?? null) !== 'PAUSED') {
                return Http::response([
                    'error' => ['code' => 100, 'message' => 'Ad must be PAUSED'],
                ], 400);
            }

            if ($validate) {
                return Http::response(['success' => true], 200);
            }

            if ($failActualAdCreate) {
                return Http::response([
                    'error' => [
                        'code' => 100,
                        'message' => 'Simulated ad create failure.',
                    ],
                ], 400);
            }

            return Http::response(['id' => 'ad-1'], 200);
        }

        return Http::response([
            'error' => [
                'code' => 100,
                'message' => 'Unexpected Meta test request: '.$method.' '.$url,
            ],
        ], 400);
    }

    private function isValidateOnly(array $data): bool
    {
        $value = $data['execution_options'] ?? null;

        if (is_array($value)) {
            return in_array('validate_only', $value, true);
        }

        return is_string($value)
            && str_contains($value, 'validate_only');
    }
}
