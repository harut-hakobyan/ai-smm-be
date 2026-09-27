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

final class AutopilotResumeTest extends TestCase
{
    use RefreshDatabase;

    public function test_failed_run_resumes_from_failed_stage_without_repeating_completed_steps(): void
    {
        Bus::fake();

        $tenant = $this->tenant('resume');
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

        Bus::fake();

        $sync = $run->steps()->where('stage', 'instagram_sync')->firstOrFail();
        $learning = $run->steps()->where('stage', 'learning')->firstOrFail();
        $director = $run->steps()->where('stage', 'director')->firstOrFail();
        $campaign = $run->steps()->where('stage', 'campaign')->firstOrFail();

        $sync->forceFill([
            'status' => 'completed',
            'attempt' => 1,
            'result' => ['synced_media' => 12],
            'started_at' => now()->subMinutes(4),
            'completed_at' => now()->subMinutes(3),
        ])->save();

        $learning->forceFill([
            'status' => 'completed',
            'attempt' => 1,
            'result' => ['learning' => ['patterns' => 5]],
            'started_at' => now()->subMinutes(3),
            'completed_at' => now()->subMinutes(2),
        ])->save();

        $director->forceFill([
            'status' => 'failed',
            'attempt' => 1,
            'error' => 'OpenAI Director timed out.',
            'started_at' => now()->subMinutes(2),
            'completed_at' => now()->subMinute(),
        ])->save();

        $run->forceFill([
            'status' => 'failed',
            'error' => 'OpenAI Director timed out.',
            'started_at' => now()->subMinutes(5),
            'completed_at' => now()->subMinute(),
        ])->save();

        $resumed = app(ResumeTenantAutopilot::class)->resume(
            $tenant,
            $run->fresh(),
            ['reason' => 'retry-timeout'],
        );

        $this->assertSame($run->id, $resumed->id);
        $this->assertSame('queued', $resumed->status);
        $this->assertNull($resumed->error);
        $this->assertNull($resumed->completed_at);

        $sync->refresh();
        $learning->refresh();
        $director->refresh();
        $campaign->refresh();

        $this->assertSame('completed', $sync->status);
        $this->assertSame(['synced_media' => 12], $sync->result);
        $this->assertSame('completed', $learning->status);
        $this->assertSame(
            ['learning' => ['patterns' => 5]],
            $learning->result,
        );

        $this->assertSame('pending', $director->status);
        $this->assertSame(1, $director->attempt);
        $this->assertNull($director->error);
        $this->assertNull($director->started_at);
        $this->assertNull($director->completed_at);
        $this->assertSame('retry-timeout', $director->request['resume']['reason'] ?? null);

        $this->assertSame('pending', $campaign->status);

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
