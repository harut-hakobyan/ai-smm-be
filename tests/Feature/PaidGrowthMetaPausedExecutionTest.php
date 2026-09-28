<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\ExecutePaidGrowthMetaPausedJob;
use App\Models\MetaAdsConnection;
use App\Models\PaidGrowthAdDraft;
use App\Models\PaidGrowthExecutionPackage;
use App\Models\PaidGrowthMetaActivationEvent;
use App\Models\PaidGrowthMetaExecution;
use App\Models\PaidGrowthMetaPerformanceSnapshot;
use App\Models\PaidGrowthPlan;
use App\Models\PaidGrowthPlanItem;
use App\Models\PaidGrowthRun;
use App\Models\SocialSourceAsset;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Models\User;
use App\Services\Social\ExecutePaidGrowthMetaPaused;
use App\Services\Social\MonitorPaidGrowthMetaPausedExecution;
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

        config()->set(
            'social.openai.paid_growth.activation_enabled',
            false,
        );

        Http::fake();

        $this->actingAs($user)
            ->postJson(
                '/api/v1/tenants/'.$tenant->slug
                .'/paid-growth/meta-executions/'.$execution->id.'/activate',
                $this->activationPayload($execution, $package),
            )
            ->assertUnprocessable()
            ->assertJsonPath(
                'message',
                'Paid Growth activation is disabled by the server safety flag.',
            );

        Http::assertNothingSent();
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

    public function test_safety_monitor_repauses_unexpected_active_campaign(): void
    {
        [$user, $tenant, $package] = $this->fixture('Monitor Meta', 'monitor-meta');

        $execution = $this->completedExecution(
            $user,
            $tenant,
            $package,
        );

        $campaignActive = true;

        Http::fake(function (HttpRequest $request) use (&$campaignActive) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            $id = basename($path);

            if ($request->method() === 'GET'
                && in_array($id, ['camp-1', 'adset-1', 'ad-1'], true)) {
                $active = $id === 'camp-1' && $campaignActive;

                return Http::response([
                    'id' => $id,
                    'status' => $active ? 'ACTIVE' : 'PAUSED',
                    'effective_status' => $active ? 'ACTIVE' : 'PAUSED',
                ], 200);
            }

            if ($request->method() === 'POST' && $id === 'camp-1') {
                $this->assertSame('PAUSED', $request->data()['status'] ?? null);
                $campaignActive = false;

                return Http::response(['success' => true], 200);
            }

            return Http::response([
                'error' => [
                    'code' => 100,
                    'message' => 'Unexpected monitor request.',
                ],
            ], 400);
        });

        $result = app(MonitorPaidGrowthMetaPausedExecution::class)
            ->sync($tenant, $execution);

        $this->assertSame('completed', $result->status);
        $this->assertNotNull($result->safety_violation_at);
        $this->assertNotNull($result->last_remote_synced_at);
        $this->assertSame(
            ['campaign'],
            $result->remote_status['violations'] ?? [],
        );
        $this->assertTrue(
            (bool) ($result->remote_status['auto_repause']['campaign']['success'] ?? false),
        );
        $this->assertSame(
            'PAUSED',
            $result->remote_status['after']['campaign']['status'] ?? null,
        );
        $this->assertTrue(
            (bool) ($result->remote_status['safe_after_sync'] ?? false),
        );
    }

    public function test_emergency_delete_works_even_when_normal_execution_switches_are_off(): void
    {
        [$user, $tenant, $package] = $this->fixture('Delete Meta', 'delete-meta');

        $execution = $this->completedExecution(
            $user,
            $tenant,
            $package,
        );

        config()->set('social.openai.paid_growth.execution_enabled', false);
        config()->set('social.openai.paid_growth.paused_write_enabled', false);

        Http::fake(function (HttpRequest $request) {
            if ($request->method() === 'DELETE') {
                return Http::response(['success' => true], 200);
            }

            return Http::response([
                'error' => [
                    'code' => 100,
                    'message' => 'Unexpected delete test request.',
                ],
            ], 400);
        });

        $this->actingAs($user)
            ->deleteJson(
                '/api/v1/tenants/'.$tenant->slug
                .'/paid-growth/meta-executions/'.$execution->id.'/remote',
                ['confirm_uuid' => $execution->uuid],
            )
            ->assertOk()
            ->assertJsonPath('data.status', 'remote_deleted')
            ->assertJsonPath('data.remote_delete_audit.success', true);

        $execution->refresh();

        $this->assertNotNull($execution->remote_deleted_at);
        $this->assertSame(
            $user->id,
            $execution->remote_delete_requested_by_user_id,
        );

        $deleteUrls = collect(Http::recorded())
            ->filter(fn (array $pair): bool =>
                $pair[0]->method() === 'DELETE'
            )
            ->map(fn (array $pair): string => $pair[0]->url())
            ->values()
            ->all();

        $this->assertSame([
            'https://graph.facebook.com/v24.0/ad-1',
            'https://graph.facebook.com/v24.0/creative-1',
            'https://graph.facebook.com/v24.0/adset-1',
            'https://graph.facebook.com/v24.0/camp-1',
        ], $deleteUrls);
    }

    public function test_emergency_delete_requires_execution_uuid_confirmation(): void
    {
        [$user, $tenant, $package] = $this->fixture('Confirm Meta', 'confirm-meta');

        $execution = $this->completedExecution(
            $user,
            $tenant,
            $package,
        );

        Http::fake();

        $this->actingAs($user)
            ->deleteJson(
                '/api/v1/tenants/'.$tenant->slug
                .'/paid-growth/meta-executions/'.$execution->id.'/remote',
                ['confirm_uuid' => 'wrong-uuid'],
            )
            ->assertUnprocessable();

        Http::assertNothingSent();
        $this->assertNull($execution->fresh()?->remote_deleted_at);
    }

    public function test_meta_execution_index_exposes_safety_monitor_state(): void
    {
        [$user, $tenant] = $this->fixture('State Meta', 'state-meta');

        config()->set(
            'social.openai.paid_growth.paused_safety_monitor_enabled',
            true,
        );

        $this->actingAs($user)
            ->getJson(
                '/api/v1/tenants/'.$tenant->slug
                .'/paid-growth/meta-executions',
            )
            ->assertOk()
            ->assertJsonPath(
                'data.paused_safety_monitor_enabled',
                true,
            )
            ->assertJsonPath('data.activation_allowed', false)
            ->assertJsonPath(
                'data.real_money_activation_allowed',
                false,
            );
    }

    public function test_performance_sync_persists_conservative_sales_metrics(): void
    {
        [$user, $tenant, $package] = $this->fixture('Performance Meta', 'performance-meta');

        $execution = $this->completedExecution(
            $user,
            $tenant,
            $package,
        );

        Http::fake(fn (HttpRequest $request) =>
            $this->performanceResponse($request)
        );

        $this->actingAs($user)
            ->postJson(
                '/api/v1/tenants/'.$tenant->slug
                .'/paid-growth/meta-executions/'.$execution->id
                .'/performance-sync',
            )
            ->assertOk()
            ->assertJsonPath(
                'data.snapshot.ad_status',
                'PAUSED',
            )
            ->assertJsonPath(
                'data.snapshot.account_currency',
                'AMD',
            )
            ->assertJsonPath(
                'data.snapshot.derived_metrics.purchase_actions',
                2,
            )
            ->assertJsonPath(
                'data.snapshot.derived_metrics.message_conversations',
                3,
            )
            ->assertJsonPath(
                'data.snapshot.derived_metrics.lead_actions',
                4,
            )
            ->assertJsonPath(
                'data.snapshot.derived_metrics.reported_roas',
                2.4896,
            )
            ->assertJsonPath(
                'data.snapshot.derived_metrics.ctr_percent',
                5.5,
            );

        $snapshot = PaidGrowthMetaPerformanceSnapshot::query()
            ->where('tenant_id', $tenant->id)
            ->where(
                'paid_growth_meta_execution_id',
                $execution->id,
            )
            ->firstOrFail();

        $this->assertSame('120.5000', (string) $snapshot->spend);
        $this->assertSame(1000, $snapshot->impressions);
        $this->assertSame(55, $snapshot->clicks);
        $this->assertSame(
            2.0,
            (float) $snapshot->derived_metrics['purchase_actions'],
        );

        $this->actingAs($user)
            ->getJson(
                '/api/v1/tenants/'.$tenant->slug
                .'/paid-growth/meta-executions',
            )
            ->assertOk()
            ->assertJsonPath(
                'data.executions.0.latest_performance_snapshot.id',
                $snapshot->id,
            );
    }

    public function test_scheduled_performance_command_captures_completed_execution(): void
    {
        [$user, $tenant, $package] = $this->fixture('Scheduled Meta', 'scheduled-meta');

        $execution = $this->completedExecution(
            $user,
            $tenant,
            $package,
        );

        Http::fake(fn (HttpRequest $request) =>
            $this->performanceResponse($request)
        );

        $this->artisan(
            'social:capture-paid-growth-meta-performance',
            ['--tenant' => $tenant->id],
        )->assertSuccessful();

        $this->assertSame(
            1,
            PaidGrowthMetaPerformanceSnapshot::query()
                ->where(
                    'paid_growth_meta_execution_id',
                    $execution->id,
                )
                ->count(),
        );
    }

    public function test_manual_pause_remains_available_when_writer_switches_are_off(): void
    {
        [$user, $tenant, $package] = $this->fixture('Pause Meta', 'pause-meta');

        $execution = $this->completedExecution(
            $user,
            $tenant,
            $package,
        );

        config()->set('social.openai.paid_growth.execution_enabled', false);
        config()->set('social.openai.paid_growth.paused_write_enabled', false);

        Http::fake(function (HttpRequest $request) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            $id = basename($path);

            if ($request->method() === 'POST'
                && in_array($id, ['ad-1', 'adset-1', 'camp-1'], true)) {
                $this->assertSame(
                    'PAUSED',
                    $request->data()['status'] ?? null,
                );

                return Http::response(['success' => true], 200);
            }

            if ($request->method() === 'GET'
                && in_array($id, ['camp-1', 'adset-1', 'ad-1'], true)) {
                return Http::response([
                    'id' => $id,
                    'status' => 'PAUSED',
                    'effective_status' => 'PAUSED',
                ], 200);
            }

            return Http::response([
                'error' => [
                    'code' => 100,
                    'message' => 'Unexpected PAUSE test request.',
                ],
            ], 400);
        });

        $this->actingAs($user)
            ->postJson(
                '/api/v1/tenants/'.$tenant->slug
                .'/paid-growth/meta-executions/'.$execution->id.'/pause',
                ['reason' => 'Owner requested immediate stop.'],
            )
            ->assertOk()
            ->assertJsonPath(
                'data.remote_status.manual_pause.all_paused',
                true,
            )
            ->assertJsonPath(
                'data.remote_status.manual_pause.reason',
                'Owner requested immediate stop.',
            );

        $execution->refresh();

        $this->assertSame(
            $user->id,
            $execution->remote_status['manual_pause']['requested_by_user_id'],
        );
        $this->assertNull($execution->error);
    }

    public function test_other_tenant_cannot_sync_performance_for_execution(): void
    {
        [$owner, $tenant, $package] = $this->fixture('Tenant A Meta', 'tenant-a-meta');
        [$otherOwner, $otherTenant] = $this->fixture('Tenant B Meta', 'tenant-b-meta');

        $execution = $this->completedExecution(
            $owner,
            $tenant,
            $package,
        );

        Http::fake();

        $this->actingAs($otherOwner)
            ->postJson(
                '/api/v1/tenants/'.$otherTenant->slug
                .'/paid-growth/meta-executions/'.$execution->id
                .'/performance-sync',
            )
            ->assertNotFound();

        Http::assertNothingSent();
    }

    public function test_activation_flag_off_blocks_without_meta_calls(): void
    {
        [$user, $tenant, $package] = $this->fixture('Activation Off', 'activation-off');

        $execution = $this->completedExecution(
            $user,
            $tenant,
            $package,
        );

        config()->set(
            'social.openai.paid_growth.activation_enabled',
            false,
        );

        Http::fake();

        $this->actingAs($user)
            ->postJson(
                '/api/v1/tenants/'.$tenant->slug
                .'/paid-growth/meta-executions/'.$execution->id
                .'/activate',
                $this->activationPayload($execution, $package),
            )
            ->assertUnprocessable()
            ->assertJsonPath(
                'message',
                'Paid Growth activation is disabled by the server safety flag.',
            );

        Http::assertNothingSent();
        $this->assertSame(
            0,
            PaidGrowthMetaActivationEvent::query()->count(),
        );
        $this->assertSame(
            'completed',
            $execution->fresh()?->status,
        );
    }

    public function test_human_confirmation_activates_once_and_manual_pause_stops_it(): void
    {
        [$user, $tenant, $package] = $this->fixture('Activation Meta', 'activation-meta');

        $execution = $this->completedExecution(
            $user,
            $tenant,
            $package,
        );

        config()->set(
            'social.openai.paid_growth.activation_enabled',
            true,
        );

        $remote = [
            'camp-1' => 'PAUSED',
            'adset-1' => 'PAUSED',
            'ad-1' => 'PAUSED',
        ];
        $activeCalls = [];

        Http::fake(function (HttpRequest $request) use (
            &$remote,
            &$activeCalls,
        ) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            $id = basename($path);

            if ($request->method() === 'GET'
                && str_ends_with($path, '/ad-1/insights')) {
                return Http::response([
                    'data' => [[
                        'ad_id' => 'ad-1',
                        'account_currency' => 'AMD',
                        'spend' => '0',
                        'impressions' => '0',
                        'clicks' => '0',
                        'reach' => '0',
                        'frequency' => null,
                        'actions' => [],
                        'action_values' => [],
                    ]],
                ], 200);
            }

            if ($request->method() === 'GET'
                && array_key_exists($id, $remote)) {
                return Http::response([
                    'id' => $id,
                    'status' => $remote[$id],
                    'effective_status' => $remote[$id],
                ], 200);
            }

            if ($request->method() === 'POST'
                && array_key_exists($id, $remote)) {
                $status = strtoupper(
                    (string) ($request->data()['status'] ?? ''),
                );

                if ($status === 'ACTIVE') {
                    $activeCalls[] = $id;
                }

                $remote[$id] = $status;

                return Http::response(['success' => true], 200);
            }

            return Http::response([
                'error' => [
                    'code' => 100,
                    'message' => 'Unexpected activation request.',
                ],
            ], 400);
        });

        $payload = $this->activationPayload(
            $execution,
            $package,
        );

        $this->actingAs($user)
            ->postJson(
                '/api/v1/tenants/'.$tenant->slug
                .'/paid-growth/meta-executions/'.$execution->id
                .'/activate',
                $payload,
            )
            ->assertOk()
            ->assertJsonPath(
                'data.execution.status',
                'active',
            )
            ->assertJsonPath(
                'data.activation_event.status',
                'activated',
            )
            ->assertJsonPath(
                'data.activation_event.result.automatic_agent_activation',
                false,
            )
            ->assertJsonPath(
                'data.activation_event.result.human_confirmation_required',
                true,
            );

        $this->assertSame(
            ['camp-1', 'adset-1', 'ad-1'],
            $activeCalls,
        );
        $this->assertSame('ACTIVE', $remote['camp-1']);
        $this->assertSame('ACTIVE', $remote['adset-1']);
        $this->assertSame('ACTIVE', $remote['ad-1']);

        $event = PaidGrowthMetaActivationEvent::query()
            ->firstOrFail();

        $this->assertSame('activated', $event->status);
        $this->assertSame($user->id, $event->requested_by_user_id);

        $callsBeforeBlockedActions = count(Http::recorded());

        $this->actingAs($user)
            ->postJson(
                '/api/v1/tenants/'.$tenant->slug
                .'/paid-growth/meta-executions/'.$execution->id
                .'/activate',
                $payload,
            )
            ->assertUnprocessable()
            ->assertJsonPath(
                'message',
                'This Meta execution was already activated once. Reactivation is intentionally unsupported.',
            );

        $this->assertCount(
            $callsBeforeBlockedActions,
            Http::recorded(),
        );

        $this->actingAs($user)
            ->postJson(
                '/api/v1/tenants/'.$tenant->slug
                .'/paid-growth/meta-executions/'.$execution->id
                .'/sync',
            )
            ->assertUnprocessable()
            ->assertJsonPath(
                'message',
                'PAUSED safety sync is not applied to an intentionally active execution. Use performance sync or Pause now.',
            );

        $this->assertCount(
            $callsBeforeBlockedActions,
            Http::recorded(),
        );

        $this->actingAs($user)
            ->postJson(
                '/api/v1/tenants/'.$tenant->slug
                .'/paid-growth/meta-executions/'.$execution->id
                .'/pause',
                ['reason' => 'Owner stopped live delivery.'],
            )
            ->assertOk()
            ->assertJsonPath('data.status', 'paused')
            ->assertJsonPath(
                'data.remote_status.manual_pause.all_paused',
                true,
            );

        $this->assertSame('PAUSED', $remote['camp-1']);
        $this->assertSame('PAUSED', $remote['adset-1']);
        $this->assertSame('PAUSED', $remote['ad-1']);
        $this->assertSame(
            'paused',
            $execution->fresh()?->status,
        );

        $this->actingAs($user)
            ->postJson(
                '/api/v1/tenants/'.$tenant->slug
                .'/paid-growth/meta-executions/'.$execution->id
                .'/sync',
            )
            ->assertOk()
            ->assertJsonPath(
                'data.remote_status.safe_after_sync',
                true,
            );
    }

    public function test_partial_activation_failure_rolls_everything_back_to_paused(): void
    {
        [$user, $tenant, $package] = $this->fixture('Activation Rollback', 'activation-rollback');

        $execution = $this->completedExecution(
            $user,
            $tenant,
            $package,
        );

        config()->set(
            'social.openai.paid_growth.activation_enabled',
            true,
        );

        $remote = [
            'camp-1' => 'PAUSED',
            'adset-1' => 'PAUSED',
            'ad-1' => 'PAUSED',
        ];

        Http::fake(function (HttpRequest $request) use (&$remote) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            $id = basename($path);

            if ($request->method() === 'GET'
                && str_ends_with($path, '/ad-1/insights')) {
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

            if ($request->method() === 'GET'
                && array_key_exists($id, $remote)) {
                return Http::response([
                    'id' => $id,
                    'status' => $remote[$id],
                    'effective_status' => $remote[$id],
                ], 200);
            }

            if ($request->method() === 'POST'
                && array_key_exists($id, $remote)) {
                $status = strtoupper(
                    (string) ($request->data()['status'] ?? ''),
                );

                if ($id === 'adset-1' && $status === 'ACTIVE') {
                    return Http::response([
                        'error' => [
                            'code' => 100,
                            'message' => 'Simulated activation failure.',
                        ],
                    ], 400);
                }

                $remote[$id] = $status;

                return Http::response(['success' => true], 200);
            }

            return Http::response([
                'error' => [
                    'code' => 100,
                    'message' => 'Unexpected activation rollback request.',
                ],
            ], 400);
        });

        $response = $this->actingAs($user)
            ->postJson(
                '/api/v1/tenants/'.$tenant->slug
                .'/paid-growth/meta-executions/'.$execution->id
                .'/activate',
                $this->activationPayload(
                    $execution,
                    $package,
                ),
            )
            ->assertUnprocessable();

        $this->assertStringContainsString(
            'Activation failed and PAUSE rollback was attempted',
            (string) $response->json('message'),
        );

        $this->assertSame('PAUSED', $remote['camp-1']);
        $this->assertSame('PAUSED', $remote['adset-1']);
        $this->assertSame('PAUSED', $remote['ad-1']);

        $event = PaidGrowthMetaActivationEvent::query()
            ->firstOrFail();

        $this->assertSame('rolled_back', $event->status);
        $this->assertTrue(
            (bool) ($event->result['rollback_all_paused'] ?? false),
        );
        $this->assertSame(
            'completed',
            $execution->fresh()?->status,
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

    private function completedExecution(
        User $user,
        Tenant $tenant,
        PaidGrowthExecutionPackage $package,
    ): PaidGrowthMetaExecution {
        return PaidGrowthMetaExecution::query()->create([
            'tenant_id' => $tenant->id,
            'paid_growth_execution_package_id' => $package->id,
            'created_by_user_id' => $user->id,
            'status' => 'completed',
            'mode' => 'paused_create',
            'graph_version' => 'v24.0',
            'ad_account_id' => 'act_123',
            'source_asset_id' => '1',
            'image_hash' => 'img-hash-1',
            'campaign_id' => 'camp-1',
            'adset_id' => 'adset-1',
            'creative_id' => 'creative-1',
            'ad_id' => 'ad-1',
            'package_snapshot_hash' => app(
                ExecutePaidGrowthMetaPaused::class,
            )->snapshotHash($package),
            'safety_snapshot' => [
                'activation_allowed' => false,
                'real_money_activation_allowed' => false,
                'all_remote_delivery_objects_verified_paused' => true,
            ],
            'started_at' => now()->subMinute(),
            'completed_at' => now(),
        ]);
    }

    private function activationPayload(
        PaidGrowthMetaExecution $execution,
        PaidGrowthExecutionPackage $package,
    ): array {
        return [
            'confirmation' => 'ACTIVATE PAID ADS',
            'execution_uuid' => $execution->uuid,
            'daily_budget' => (float) $package->daily_budget_major,
            'currency' => (string) $package->currency,
        ];
    }

    private function performanceResponse(
        HttpRequest $request,
    ) {
        $url = $request->url();
        $path = (string) parse_url($url, PHP_URL_PATH);
        $id = basename($path);

        if ($request->method() === 'GET'
            && str_ends_with($path, '/ad-1/insights')) {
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
                        ['action_type' => 'purchase', 'value' => '2'],
                        ['action_type' => 'offsite_conversion.fb_pixel_purchase', 'value' => '2'],
                        ['action_type' => 'omni_purchase', 'value' => '2'],
                        ['action_type' => 'messaging_conversation_started', 'value' => '3'],
                        ['action_type' => 'lead', 'value' => '4'],
                    ],
                    'action_values' => [
                        ['action_type' => 'purchase', 'value' => '300'],
                        ['action_type' => 'offsite_conversion.fb_pixel_purchase', 'value' => '300'],
                    ],
                ]],
            ], 200);
        }

        if ($request->method() === 'GET'
            && in_array($id, ['camp-1', 'adset-1', 'ad-1'], true)) {
            return Http::response([
                'id' => $id,
                'status' => 'PAUSED',
                'effective_status' => 'PAUSED',
            ], 200);
        }

        return Http::response([
            'error' => [
                'code' => 100,
                'message' => 'Unexpected performance request: '.$request->method().' '.$url,
            ],
        ], 400);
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
