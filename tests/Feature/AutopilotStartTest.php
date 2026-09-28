<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RunTenantAutopilotJob;
use App\Models\SocialConnection;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Services\Social\ResumeTenantAutopilot;
use App\Services\Social\StartTenantAutopilot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

final class AutopilotStartTest extends TestCase
{
    use RefreshDatabase;

    public function test_start_creates_persisted_stage_plan_and_dispatches_once(): void
    {
        Bus::fake();

        $tenant = $this->tenant('autopilot-start');
        $this->enableCoreAutopilot();
        $this->connectInstagram($tenant);

        TenantSetting::query()->create([
            'tenant_id' => $tenant->id,
            'autopilot_enabled' => true,
            'publishing_enabled' => false,
            'approval_mode' => 'approval_required',
        ]);

        $service = app(StartTenantAutopilot::class);

        $first = $service->start(
            $tenant,
            'test',
            ['source' => 'feature-test'],
        );

        $this->assertSame('queued', $first->status);
        $this->assertSame('approval', $first->mode);

        $stages = $first->steps()
            ->orderBy('sequence')
            ->pluck('stage')
            ->all();

        $this->assertSame([
            'instagram_sync',
            'trend_intelligence',
            'market_intelligence',
            'learning',
            'revenue_intelligence',
            'director',
            'asset_check',
            'campaign',
            'creator_critic',
            'calendar',
            'visual',
            'approval',
            'publisher_ready',
        ], $stages);

        $this->assertSame(
            13,
            $first->steps()->where('status', 'pending')->count(),
        );

        $second = $service->start(
            $tenant,
            'test',
            ['source' => 'duplicate-attempt'],
        );

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, $tenant->autopilotRuns()->count());

        Bus::assertDispatchedTimes(RunTenantAutopilotJob::class, 1);
        Bus::assertDispatched(
            RunTenantAutopilotJob::class,
            static fn (RunTenantAutopilotJob $job): bool =>
                $job->tenantId === $tenant->id
                && $job->runId === $first->id,
        );
    }

    public function test_resume_reuses_same_run_and_only_retries_failed_stage(): void
    {
        Bus::fake();

        $tenant = $this->tenant('autopilot-resume');
        $this->enableCoreAutopilot();
        $this->connectInstagram($tenant);

        TenantSetting::query()->create([
            'tenant_id' => $tenant->id,
            'autopilot_enabled' => true,
            'publishing_enabled' => false,
            'approval_mode' => 'approval_required',
        ]);

        $run = app(StartTenantAutopilot::class)->start(
            $tenant,
            'test',
            ['source' => 'resume-test'],
        );

        $sync = $run->steps()->where('stage', 'instagram_sync')->firstOrFail();
        $learning = $run->steps()->where('stage', 'learning')->firstOrFail();

        $sync->forceFill([
            'status' => 'completed',
            'attempt' => 1,
            'result' => ['synced_media' => 12],
            'started_at' => now()->subMinute(),
            'completed_at' => now()->subSeconds(30),
        ])->save();

        $learning->forceFill([
            'status' => 'failed',
            'attempt' => 1,
            'error' => 'simulated timeout',
            'started_at' => now()->subSeconds(20),
            'completed_at' => now()->subSeconds(5),
        ])->save();

        $run->forceFill([
            'status' => 'failed',
            'error' => 'simulated timeout',
            'completed_at' => now()->subSeconds(5),
        ])->save();

        Bus::fake();

        $resumed = app(ResumeTenantAutopilot::class)->resume(
            $tenant,
            $run->fresh(),
            ['source' => 'feature-test-resume'],
        );

        $this->assertSame($run->id, $resumed->id);
        $this->assertSame('queued', $resumed->status);
        $this->assertNull($resumed->error);
        $this->assertNull($resumed->completed_at);

        $resumedSync = $resumed->steps->firstWhere('stage', 'instagram_sync');
        $resumedLearning = $resumed->steps->firstWhere('stage', 'learning');
        $resumedDirector = $resumed->steps->firstWhere('stage', 'director');

        $this->assertSame('completed', $resumedSync?->status);
        $this->assertSame(['synced_media' => 12], $resumedSync?->result);
        $this->assertSame(1, $resumedSync?->attempt);

        $this->assertSame('pending', $resumedLearning?->status);
        $this->assertNull($resumedLearning?->error);
        $this->assertSame(1, $resumedLearning?->attempt);
        $this->assertNull($resumedLearning?->completed_at);
        $this->assertSame(
            'feature-test-resume',
            $resumedLearning?->request['resume']['source'] ?? null,
        );

        $this->assertSame('pending', $resumedDirector?->status);
        $this->assertSame(1, $tenant->autopilotRuns()->count());

        Bus::assertDispatchedTimes(RunTenantAutopilotJob::class, 1);
        Bus::assertDispatched(
            RunTenantAutopilotJob::class,
            static fn (RunTenantAutopilotJob $job): bool =>
                $job->tenantId === $tenant->id
                && $job->runId === $run->id,
        );
    }

    private function enableCoreAutopilot(): void
    {
        config()->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        config()->set('social.openai.api_key', 'test-openai-key');
        config()->set('social.openai.director.enabled', true);
        config()->set('social.openai.revenue.enabled', true);
        config()->set('social.openai.creator.enabled', true);
        config()->set('social.openai.critic.enabled', true);
        config()->set('social.openai.visual.enabled', true);
    }

    private function connectInstagram(Tenant $tenant): void
    {
        SocialConnection::query()->create([
            'tenant_id' => $tenant->id,
            'platform' => 'instagram',
            'account_id' => 'ig-'.$tenant->id,
            'username' => 'tenant_'.$tenant->id,
            'access_token' => 'test-access-token',
            'scopes' => ['instagram_business_content_publish'],
            'status' => 'active',
            'connected_at' => now(),
            'token_expires_at' => now()->addDay(),
        ]);
    }

    private function tenant(string $slug): Tenant
    {
        return Tenant::query()->create([
            'name' => ucfirst($slug),
            'slug' => $slug,
            'status' => 'active',
            'timezone' => 'Asia/Yerevan',
        ]);
    }
}
