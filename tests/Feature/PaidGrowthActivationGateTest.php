<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\MetaAdsConnection;
use App\Models\PaidGrowthAdDraft;
use App\Models\PaidGrowthExecutionPackage;
use App\Models\PaidGrowthMetaActivationEvent;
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

final class PaidGrowthActivationGateTest extends TestCase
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
            'social.openai.paid_growth.activation_enabled',
            false,
        );
    }

    public function test_activation_flag_off_blocks_with_zero_meta_calls(): void
    {
        [$user, $tenant, $execution, $package] = $this->fixture('Gate Off', 'gate-off');

        Http::fake();

        $this->actingAs($user)
            ->postJson(
                '/api/v1/tenants/'.$tenant->slug
                .'/paid-growth/meta-executions/'.$execution->id.'/activate',
                $this->confirmation($execution, $package),
            )
            ->assertUnprocessable()
            ->assertJsonPath(
                'message',
                'Paid Growth activation is disabled by the server safety flag.',
            );

        Http::assertNothingSent();
        $this->assertSame(0, PaidGrowthMetaActivationEvent::query()->count());
    }

    public function test_stale_monitoring_snapshot_blocks_activation_before_meta_calls(): void
    {
        [$user, $tenant, $execution, $package] = $this->fixture('Stale Gate', 'stale-gate');

        config()->set(
            'social.openai.paid_growth.activation_enabled',
            true,
        );

        $execution->latestSnapshot()->firstOrFail()->forceFill([
            'observed_at' => now()->subMinutes(31),
        ])->save();

        Http::fake();

        $this->actingAs($user)
            ->postJson(
                '/api/v1/tenants/'.$tenant->slug
                .'/paid-growth/meta-executions/'.$execution->id.'/activate',
                $this->confirmation($execution, $package),
            )
            ->assertUnprocessable()
            ->assertJsonPath(
                'message',
                'Activation requires a Meta monitoring snapshot from the last 30 minutes.',
            );

        Http::assertNothingSent();
    }

    public function test_human_confirmation_activates_once_after_live_preflight(): void
    {
        [$user, $tenant, $execution, $package] = $this->fixture('Activate Shop', 'activate-shop');

        config()->set(
            'social.openai.paid_growth.activation_enabled',
            true,
        );

        $remote = [
            'campaign-1' => 'PAUSED',
            'adset-1' => 'PAUSED',
            'ad-1' => 'PAUSED',
        ];
        $activeCalls = [];

        Http::fake(function (HttpRequest $request) use (
            &$remote,
            &$activeCalls,
        ) {
            $path = parse_url($request->url(), PHP_URL_PATH) ?: '';
            $id = basename($path);

            if (str_ends_with($path, '/ad-1/insights')) {
                return Http::response([
                    'data' => [[
                        'ad_id' => 'ad-1',
                        'account_currency' => 'AMD',
                        'spend' => '0.00',
                        'impressions' => '0',
                        'clicks' => '0',
                        'reach' => '0',
                        'actions' => [],
                        'action_values' => [],
                    ]],
                ], 200);
            }

            if (array_key_exists($id, $remote)
                && $request->method() === 'GET') {
                return Http::response([
                    'status' => $remote[$id],
                    'effective_status' => $remote[$id],
                ], 200);
            }

            if (array_key_exists($id, $remote)
                && $request->method() === 'POST') {
                $status = (string) ($request->data()['status'] ?? '');

                if ($status === 'ACTIVE') {
                    $activeCalls[] = $id;
                }

                $remote[$id] = $status;

                return Http::response(['success' => true], 200);
            }

            return Http::response([
                'error' => ['message' => 'Unexpected activation test request'],
            ], 400);
        });

        $this->actingAs($user)
            ->postJson(
                '/api/v1/tenants/'.$tenant->slug
                .'/paid-growth/meta-executions/'.$execution->id.'/activate',
                $this->confirmation($execution, $package),
            )
            ->assertOk()
            ->assertJsonPath(
                'data.activation_event.status',
                'activated',
            )
            ->assertJsonPath(
                'data.activation_event.remote_statuses.campaign.status',
                'ACTIVE',
            )
            ->assertJsonPath(
                'data.activation_event.remote_statuses.adset.status',
                'ACTIVE',
            )
            ->assertJsonPath(
                'data.activation_event.remote_statuses.ad.status',
                'ACTIVE',
            );

        $this->assertSame(
            ['campaign-1', 'adset-1', 'ad-1'],
            $activeCalls,
        );
        $this->assertSame('ACTIVE', $remote['campaign-1']);
        $this->assertSame('ACTIVE', $remote['adset-1']);
        $this->assertSame('ACTIVE', $remote['ad-1']);

        $event = PaidGrowthMetaActivationEvent::query()->firstOrFail();
        $this->assertSame('activated', $event->status);
        $this->assertSame($user->id, $event->requested_by_user_id);
        $this->assertSame('100.00', number_format(
            (float) $event->confirmation_snapshot['daily_budget'],
            2,
            '.',
            '',
        ));
        $this->assertSame('AMD', $event->confirmation_snapshot['currency']);

        $callsBeforeRetry = count(Http::recorded());

        $this->actingAs($user)
            ->postJson(
                '/api/v1/tenants/'.$tenant->slug
                .'/paid-growth/meta-executions/'.$execution->id.'/activate',
                $this->confirmation($execution, $package),
            )
            ->assertUnprocessable()
            ->assertJsonPath(
                'message',
                'This Meta execution was already activated once. Reactivation is intentionally unsupported.',
            );

        $this->assertCount($callsBeforeRetry, Http::recorded());
    }

    public function test_partial_activation_failure_rolls_all_remote_objects_back_to_paused(): void
    {
        [$user, $tenant, $execution, $package] = $this->fixture('Rollback Shop', 'rollback-shop');

        config()->set(
            'social.openai.paid_growth.activation_enabled',
            true,
        );

        $remote = [
            'campaign-1' => 'PAUSED',
            'adset-1' => 'PAUSED',
            'ad-1' => 'PAUSED',
        ];

        Http::fake(function (HttpRequest $request) use (&$remote) {
            $path = parse_url($request->url(), PHP_URL_PATH) ?: '';
            $id = basename($path);

            if (str_ends_with($path, '/ad-1/insights')) {
                return Http::response([
                    'data' => [[
                        'ad_id' => 'ad-1',
                        'account_currency' => 'AMD',
                        'spend' => '0',
                        'impressions' => '0',
                        'clicks' => '0',
                        'reach' => '0',
                        'actions' => [],
                        'action_values' => [],
                    ]],
                ], 200);
            }

            if (array_key_exists($id, $remote)
                && $request->method() === 'GET') {
                return Http::response([
                    'status' => $remote[$id],
                    'effective_status' => $remote[$id],
                ], 200);
            }

            if (array_key_exists($id, $remote)
                && $request->method() === 'POST') {
                $status = (string) ($request->data()['status'] ?? '');

                if ($id === 'adset-1' && $status === 'ACTIVE') {
                    return Http::response([
                        'error' => [
                            'code' => 100,
                            'message' => 'Activation test failure',
                        ],
                    ], 400);
                }

                $remote[$id] = $status;

                return Http::response(['success' => true], 200);
            }

            return Http::response([
                'error' => ['message' => 'Unexpected rollback test request'],
            ], 400);
        });

        $this->actingAs($user)
            ->postJson(
                '/api/v1/tenants/'.$tenant->slug
                .'/paid-growth/meta-executions/'.$execution->id.'/activate',
                $this->confirmation($execution, $package),
            )
            ->assertUnprocessable()
            ->assertJsonPath(
                'message',
                'Activation failed and PAUSE rollback was attempted: Meta activation failed (HTTP 400 / 100 / Activation test failure).',
            );

        $this->assertSame('PAUSED', $remote['campaign-1']);
        $this->assertSame('PAUSED', $remote['adset-1']);
        $this->assertSame('PAUSED', $remote['ad-1']);

        $event = PaidGrowthMetaActivationEvent::query()->firstOrFail();
        $this->assertSame('rolled_back', $event->status);
        $this->assertNotNull($event->rolled_back_at);
        $this->assertTrue(
            (bool) ($event->result['rollback_all_paused'] ?? false),
        );
    }

    /**
     * @return array{0:User,1:Tenant,2:PaidGrowthMetaExecution,3:PaidGrowthExecutionPackage}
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
            'access_token' => 'activation-token-'.$tenant->id,
            'selected_ad_account_id' => 'act_100'.$tenant->id,
            'selected_ad_account_name' => 'Tenant Ads',
            'selected_ad_account_currency' => 'AMD',
            'selected_page_id' => 'page-1',
            'selected_page_name' => 'Tenant Page',
            'selected_instagram_actor_id' => 'ig-1',
            'selected_instagram_username' => 'tenant_shop',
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
            'started_at' => now()->subMinutes(5),
            'completed_at' => now()->subMinutes(4),
        ]);

        $plan = PaidGrowthPlan::query()->create([
            'tenant_id' => $tenant->id,
            'paid_growth_run_id' => $run->id,
            'status' => 'active',
            'execution_mode' => 'planning_only',
            'objective' => 'orders',
            'currency' => 'AMD',
            'suggested_daily_test_budget' => 100,
            'max_daily_budget_guardrail' => 100,
            'rules' => ['real_money_execution_allowed' => false],
            'planned_at' => now()->subMinutes(4),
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
            'suggested_daily_budget' => 100,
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
            'daily_budget' => 100,
            'commercial_snapshot' => [],
            'targeting_snapshot' => [],
            'creative_snapshot' => [],
            'meta_payload_preview' => [],
            'readiness' => ['human_approval' => true],
            'safety_constraints' => [],
            'approved_by_user_id' => $user->id,
            'approved_at' => now()->subMinutes(3),
            'expires_at' => now()->addDays(7),
        ]);

        $package = PaidGrowthExecutionPackage::query()->create([
            'tenant_id' => $tenant->id,
            'paid_growth_ad_draft_id' => $draft->id,
            'status' => 'approved',
            'version' => 1,
            'graph_version' => 'v24.0',
            'ad_account_id' => 'act_100'.$tenant->id,
            'page_id' => 'page-1',
            'instagram_actor_id' => 'ig-1',
            'currency' => 'AMD',
            'daily_budget_major' => 100,
            'daily_budget_minor' => 10000,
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
            'approved_at' => now()->subMinutes(2),
            'expires_at' => now()->addDays(7),
        ]);

        $execution = PaidGrowthMetaExecution::query()->create([
            'tenant_id' => $tenant->id,
            'paid_growth_execution_package_id' => $package->id,
            'created_by_user_id' => $user->id,
            'status' => 'completed',
            'idempotency_key' => hash('sha256', 'activation-'.$tenant->id),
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
            'started_at' => now()->subMinutes(2),
            'completed_at' => now()->subMinute(),
        ]);

        PaidGrowthMetaExecutionSnapshot::query()->create([
            'tenant_id' => $tenant->id,
            'paid_growth_meta_execution_id' => $execution->id,
            'campaign_status' => 'PAUSED',
            'campaign_effective_status' => 'PAUSED',
            'adset_status' => 'PAUSED',
            'adset_effective_status' => 'PAUSED',
            'ad_status' => 'PAUSED',
            'ad_effective_status' => 'PAUSED',
            'account_currency' => 'AMD',
            'spend' => 0,
            'impressions' => 0,
            'clicks' => 0,
            'reach' => 0,
            'actions' => [],
            'action_values' => [],
            'derived_metrics' => [],
            'raw_insights' => [],
            'observed_at' => now(),
        ]);

        return [$user, $tenant, $execution, $package];
    }

    private function confirmation(
        PaidGrowthMetaExecution $execution,
        PaidGrowthExecutionPackage $package,
    ): array {
        return [
            'confirmation' => 'ACTIVATE PAID ADS',
            'execution_uuid' => $execution->uuid,
            'daily_budget' => (float) $package->daily_budget_major,
            'currency' => $package->currency,
        ];
    }
}
