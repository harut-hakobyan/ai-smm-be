<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RunTenantAutopilotJob;
use App\Models\SocialConnection;
use App\Models\Tenant;
use App\Models\TenantSetting;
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
            'learning',
            'director',
            'campaign',
            'creator_critic',
            'calendar',
            'visual',
            'approval',
            'publisher_ready',
        ], $stages);

        $this->assertSame(
            9,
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

    private function enableCoreAutopilot(): void
    {
        config()->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        config()->set('social.openai.api_key', 'test-openai-key');
        config()->set('social.openai.director.enabled', true);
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
