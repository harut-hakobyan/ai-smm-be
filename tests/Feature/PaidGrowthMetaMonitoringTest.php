<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\MetaAdsConnection;
use App\Models\PaidGrowthAdDraft;
use App\Models\PaidGrowthExecutionPackage;
use App\Models\PaidGrowthMetaExecution;
use App\Models\PaidGrowthMetaExecutionSnapshot;
use App\Models\PaidGrowthPlan;
use App\Models\PaidGrowthPlanItem;
use App\Models\PaidGrowthRun;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class PaidGrowthMetaMonitoringTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set(
            'social.meta_ads.graph_base_url',
            'https://graph.facebook.com',
        );
        config()->set('social.meta_ads.graph_version', 'v24.0');
        config()->set(
            'social.openai.paid_growth.execution_enabled',
            false,
        );
    }

    public function test_sync_persists_status_spend_and_commercial_action_metrics(): void
    {
        [$user, $tenant, $execution] = $this->fixture('Monitor Shop', 'monitor-shop');

        Http::fake(fn (HttpRequest $request) =>
            $this->monitorResponse($request)
        );

        $this->actingAs($user)
            ->postJson(
                '/api/v1/tenants/'.$tenant->slug
                .'/paid-growth/meta-executions/'.$execution->id.'/sync',
            )
            ->assertOk()
            ->assertJsonPath('data.snapshot.ad_status', 'ACTIVE')
            ->assertJsonPath('data.snapshot.account_currency', 'AMD')
            ->assertJsonPath('data.snapshot.spend', '120.5000')
            ->assertJsonPath('data.snapshot.impressions', 1000)
            ->assertJsonPath('data.snapshot.clicks', 55)
            ->assertJsonPath('data.snapshot.reach', 800)
            ->assertJsonPath(
                'data.snapshot.derived_metrics.purchase_actions',
                2,
            )
            ->assertJsonPath(
                'data.snapshot.derived_metrics.message_conversations',
                3,
            )
            ->assertJsonPath(
                'data.snapshot.derived_metrics.cost_per_purchase_action',
                60.25,
            )
            ->assertJsonPath(
                'data.snapshot.derived_metrics.reported_roas',
                2.4896,
            );

        $snapshot = PaidGrowthMetaExecutionSnapshot::query()
            ->where('tenant_id', $tenant->id)
            ->where('paid_growth_meta_execution_id', $execution->id)
            ->firstOrFail();

        $this->assertSame('120.5000', (string) $snapshot->spend);
        $this->assertSame(2.0, (float) $snapshot->derived_metrics['purchase_actions']);
        $this->assertSame(3.0, (float) $snapshot->derived_metrics['message_conversations']);
    }

    public function test_pause_remains_available_when_creation_kill_switch_is_off(): void
    {
        [$user, $tenant, $execution] = $this->fixture('Pause Shop', 'pause-shop');

        $pauseCalls = [];

        Http::fake(function (HttpRequest $request) use (&$pauseCalls) {
            $path = parse_url($request->url(), PHP_URL_PATH) ?: '';

            if ($request->method() === 'POST'
                && preg_match('~/(ad-1|adset-1|campaign-1)$~', $path) === 1) {
                $pauseCalls[] = basename($path);

                return Http::response(['success' => true], 200);
            }

            if ($request->method() === 'GET'
                && preg_match('~/(ad-1|adset-1|campaign-1)$~', $path) === 1) {
                return Http::response([
                    'status' => 'PAUSED',
                    'effective_status' => 'PAUSED',
                ], 200);
            }

            return Http::response([
                'error' => ['message' => 'Unexpected test request'],
            ], 400);
        });

        $this->actingAs($user)
            ->postJson(
                '/api/v1/tenants/'.$tenant->slug
                .'/paid-growth/meta-executions/'.$execution->id.'/pause',
                ['reason' => 'Owner requested immediate stop.'],
            )
            ->assertOk()
            ->assertJsonPath('data.remote_statuses.campaign.status', 'PAUSED')
            ->assertJsonPath('data.remote_statuses.adset.status', 'PAUSED')
            ->assertJsonPath('data.remote_statuses.ad.status', 'PAUSED')
            ->assertJsonPath('data.activation_allowed', false);

        sort($pauseCalls);
        $this->assertSame(
            ['ad-1', 'adset-1', 'campaign-1'],
            $pauseCalls,
        );

        $execution->refresh();
        $this->assertSame(
            'Owner requested immediate stop.',
            $execution->result['last_manual_pause']['reason'],
        );

        $this->actingAs($user)
            ->postJson(
                '/api/v1/tenants/'.$tenant->slug
                .'/paid-growth/meta-executions/'.$execution->id.'/activate',
            )
            ->assertNotFound();
    }

    public function test_daily_spend_guardrail_auto_pauses_active_remote_objects(): void
    {
        [$user, $tenant, $execution] = $this->fixture('Guardrail Shop', 'guardrail-shop');

        $execution->package()->firstOrFail()->forceFill([
            'daily_budget_major' => 100,
        ])->save();

        $remote = [
            'campaign-1' => 'ACTIVE',
            'adset-1' => 'ACTIVE',
            'ad-1' => 'ACTIVE',
        ];
        $pauseCalls = [];

        Http::fake(function (HttpRequest $request) use (
            &$remote,
            &$pauseCalls,
        ) {
            $path = parse_url($request->url(), PHP_URL_PATH) ?: '';
            $id = basename($path);

            if (str_ends_with($path, '/ad-1/insights')) {
                $datePreset = (string) ($request->data()['date_preset'] ?? '');

                return Http::response([
                    'data' => [[
                        'ad_id' => 'ad-1',
                        'account_currency' => 'AMD',
                        'spend' => $datePreset === 'today' ? '100.00' : '100.00',
                        'impressions' => '1000',
                        'clicks' => '50',
                        'reach' => '800',
                        'frequency' => '1.25',
                        'actions' => [],
                        'action_values' => [],
                    ]],
                ], 200);
            }

            if (array_key_exists($id, $remote)
                && $request->method() === 'POST') {
                $status = (string) ($request->data()['status'] ?? '');
                if ($status === 'PAUSED') {
                    $pauseCalls[] = $id;
                    $remote[$id] = 'PAUSED';
                    return Http::response(['success' => true], 200);
                }
            }

            if (array_key_exists($id, $remote)
                && $request->method() === 'GET') {
                return Http::response([
                    'status' => $remote[$id],
                    'effective_status' => $remote[$id],
                ], 200);
            }

            return Http::response([
                'error' => ['message' => 'Unexpected guardrail test request'],
            ], 400);
        });

        $this->actingAs($user)
            ->postJson(
                '/api/v1/tenants/'.$tenant->slug
                .'/paid-growth/meta-executions/'.$execution->id.'/sync',
            )
            ->assertOk()
            ->assertJsonPath(
                'data.snapshot.derived_metrics.today_spend',
                100,
            )
            ->assertJsonPath(
                'data.snapshot.derived_metrics.daily_budget_guardrail',
                100,
            )
            ->assertJsonPath(
                'data.snapshot.derived_metrics.daily_guardrail_reached',
                true,
            )
            ->assertJsonPath(
                'data.snapshot.derived_metrics.automatic_pause_triggered',
                true,
            )
            ->assertJsonPath('data.snapshot.campaign_status', 'PAUSED')
            ->assertJsonPath('data.snapshot.adset_status', 'PAUSED')
            ->assertJsonPath('data.snapshot.ad_status', 'PAUSED');

        sort($pauseCalls);
        $this->assertSame(
            ['ad-1', 'adset-1', 'campaign-1'],
            $pauseCalls,
        );
    }

    public function test_monitoring_is_tenant_isolated(): void
    {
        [, $firstTenant, $firstExecution] = $this->fixture('First Monitor', 'first-monitor');
        [$secondUser, $secondTenant] = $this->fixture('Second Monitor', 'second-monitor');

        Http::fake();

        $this->actingAs($secondUser)
            ->postJson(
                '/api/v1/tenants/'.$secondTenant->slug
                .'/paid-growth/meta-executions/'.$firstExecution->id.'/sync',
            )
            ->assertNotFound();

        Http::assertNothingSent();

        $this->assertSame(
            0,
            PaidGrowthMetaExecutionSnapshot::query()
                ->where('tenant_id', $firstTenant->id)
                ->count(),
        );
    }

    /**
     * @return array{0:User,1:Tenant,2:PaidGrowthMetaExecution}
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

        MetaAdsConnection::query()->create([
            'tenant_id' => $tenant->id,
            'status' => 'active',
            'meta_user_id' => 'meta-user-'.$tenant->id,
            'meta_user_name' => 'Meta Owner',
            'access_token' => 'monitor-token-'.$tenant->id,
            'selected_ad_account_id' => 'act_100'.$tenant->id,
            'selected_ad_account_name' => 'Tenant Ads',
            'selected_ad_account_currency' => 'AMD',
            'selected_ad_account_status' => 1,
            'capabilities' => [
                'required_permissions_ready' => true,
                'execution_allowed' => false,
            ],
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);

        $run = PaidGrowthRun::query()->create([
            'tenant_id' => $tenant->id,
            'status' => 'completed',
            'trigger' => 'test',
            'request' => [],
            'result' => [],
            'started_at' => now()->subMinutes(3),
            'completed_at' => now()->subMinutes(2),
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
            'rules' => ['real_money_execution_allowed' => false],
            'planned_at' => now()->subMinutes(2),
        ]);

        $item = PaidGrowthPlanItem::query()->create([
            'tenant_id' => $tenant->id,
            'paid_growth_plan_id' => $plan->id,
            'sequence' => 1,
            'product_name' => 'Verified Product',
            'commercial_goal' => 'direct_order',
            'primary_kpi' => 'orders',
            'audience_type' => 'broad_acquisition',
            'audience_hypothesis' => 'Broad commercial audience.',
            'audience_constraints' => [],
            'creative_asset_ids' => [1],
            'creative_direction' => 'Use verified media.',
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
            'status' => 'approved',
            'version' => 1,
            'objective_intent' => 'messages',
            'destination' => 'instagram_dm',
            'currency' => 'AMD',
            'daily_budget' => 10000,
            'commercial_snapshot' => [],
            'targeting_snapshot' => [],
            'creative_snapshot' => [],
            'meta_payload_preview' => [],
            'readiness' => ['human_approval' => true],
            'safety_constraints' => [],
            'approved_by_user_id' => $user->id,
            'approved_at' => now()->subMinutes(2),
        ]);

        $package = PaidGrowthExecutionPackage::query()->create([
            'tenant_id' => $tenant->id,
            'paid_growth_ad_draft_id' => $draft->id,
            'status' => 'approved',
            'version' => 1,
            'graph_version' => 'v24.0',
            'ad_account_id' => 'act_100'.$tenant->id,
            'page_id' => 'page-1',
            'currency' => 'AMD',
            'daily_budget_major' => 10000,
            'daily_budget_minor' => 1000000,
            'copy_snapshot' => [],
            'campaign_payload' => ['status' => 'PAUSED'],
            'adset_payload' => ['status' => 'PAUSED'],
            'creative_payload' => [],
            'ad_payload' => ['status' => 'PAUSED'],
            'readiness' => [],
            'safety_constraints' => [
                'activation_allowed' => false,
                'real_money_execution_allowed' => false,
            ],
            'approved_by_user_id' => $user->id,
            'approved_at' => now()->subMinute(),
        ]);

        $execution = PaidGrowthMetaExecution::query()->create([
            'tenant_id' => $tenant->id,
            'paid_growth_execution_package_id' => $package->id,
            'created_by_user_id' => $user->id,
            'status' => 'completed',
            'idempotency_key' => hash(
                'sha256',
                'monitor-'.$tenant->id,
            ),
            'graph_version' => 'v24.0',
            'ad_account_id' => 'act_100'.$tenant->id,
            'campaign_id' => 'campaign-1',
            'adset_id' => 'adset-1',
            'creative_id' => 'creative-1',
            'ad_id' => 'ad-1',
            'request_snapshot' => [],
            'result' => [
                'activation_allowed' => false,
                'real_money_execution_allowed' => false,
            ],
            'started_at' => now()->subMinute(),
            'completed_at' => now()->subSeconds(30),
        ]);

        return [$user, $tenant, $execution];
    }

    private function monitorResponse(HttpRequest $request)
    {
        $path = parse_url($request->url(), PHP_URL_PATH) ?: '';

        if (str_ends_with($path, '/ad-1/insights')) {
            return Http::response([
                'data' => [[
                    'ad_id' => 'ad-1',
                    'account_currency' => 'AMD',
                    'spend' => '120.50',
                    'impressions' => '1000',
                    'clicks' => '55',
                    'reach' => '800',
                    'frequency' => '1.25',
                    'actions' => [
                        [
                            'action_type' => 'offsite_conversion.fb_pixel_purchase',
                            'value' => '2',
                        ],
                        [
                            'action_type' => 'onsite_conversion.messaging_conversation_started_7d',
                            'value' => '3',
                        ],
                    ],
                    'action_values' => [
                        [
                            'action_type' => 'offsite_conversion.fb_pixel_purchase',
                            'value' => '300',
                        ],
                    ],
                ]],
            ], 200);
        }

        if (preg_match('~/(campaign-1|adset-1|ad-1)$~', $path) === 1) {
            return Http::response([
                'status' => 'ACTIVE',
                'effective_status' => 'ACTIVE',
            ], 200);
        }

        return Http::response([
            'error' => ['message' => 'Unexpected test request'],
        ], 400);
    }
}
