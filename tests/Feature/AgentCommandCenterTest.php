<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\SocialAutopilotRun;
use App\Models\SocialAutopilotStep;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Models\User;
use App\Services\Social\TrackAgentActivity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class AgentCommandCenterTest extends TestCase
{
    use RefreshDatabase;

    public function test_command_center_returns_pipeline_events_and_recent_runs(): void
    {
        [$user, $tenant] = $this->fixture();
        [$run, $trend] = $this->runFixture($tenant);

        app(TrackAgentActivity::class)->stepStarted($tenant, $run, $trend);
        app(TrackAgentActivity::class)->stepCompleted(
            $tenant,
            $run,
            $trend,
            [
                'status' => 'refreshed',
                'trend_state' => [
                    'reliable_count' => 6,
                    'provisional_count' => 3,
                ],
            ],
            'completed',
        );

        $trend->forceFill([
            'status' => 'completed',
            'completed_at' => now(),
            'result' => [
                'status' => 'refreshed',
                'trend_state' => [
                    'reliable_count' => 6,
                    'provisional_count' => 3,
                ],
            ],
        ])->save();

        $this->actingAs($user)
            ->getJson('/api/v1/tenants/'.$tenant->slug.'/agent-command-center')
            ->assertOk()
            ->assertJsonPath('data.run.id', $run->id)
            ->assertJsonCount(12, 'data.pipeline')
            ->assertJsonPath('data.pipeline.1.key', 'trend_intelligence')
            ->assertJsonPath('data.pipeline.1.status', 'completed')
            ->assertJsonPath('data.events.0.agent_key', 'trend_intelligence')
            ->assertJsonPath('data.events.0.event_type', 'handoff')
            ->assertJsonPath('data.recent_runs.0.id', $run->id);
    }

    public function test_creator_critic_stage_is_split_into_two_visible_agent_events(): void
    {
        [, $tenant] = $this->fixture();
        $run = SocialAutopilotRun::query()->create([
            'tenant_id' => $tenant->id,
            'status' => 'running',
            'trigger' => 'test',
            'mode' => 'approval',
            'started_at' => now(),
        ]);

        $step = SocialAutopilotStep::query()->create([
            'tenant_id' => $tenant->id,
            'social_autopilot_run_id' => $run->id,
            'sequence' => 50,
            'stage' => 'creator_critic',
            'status' => 'running',
            'attempt' => 1,
            'started_at' => now(),
        ]);

        app(TrackAgentActivity::class)->stepCompleted(
            $tenant,
            $run,
            $step,
            [
                'generation_run_id' => 10,
                'result' => [
                    'groups' => 3,
                    'approved' => 2,
                    'needs_revision' => 1,
                    'rejected' => 0,
                ],
            ],
            'completed',
        );

        $this->assertDatabaseHas('social_agent_events', [
            'social_autopilot_run_id' => $run->id,
            'agent_key' => 'creator',
            'event_type' => 'completed',
        ]);
        $this->assertDatabaseHas('social_agent_events', [
            'social_autopilot_run_id' => $run->id,
            'agent_key' => 'critic',
            'event_type' => 'decision',
        ]);
    }

    /** @return array{0:User,1:Tenant} */
    private function fixture(): array
    {
        $user = User::query()->create([
            'name' => 'Command Center Owner',
            'email' => 'command-center-'.uniqid().'@example.com',
            'password' => 'password-1234',
        ]);

        $tenant = Tenant::query()->create([
            'name' => 'Command Center',
            'slug' => 'command-center-'.uniqid(),
            'status' => 'active',
            'timezone' => 'Asia/Yerevan',
        ]);

        $tenant->users()->attach($user->id, ['role' => 'owner']);

        TenantSetting::query()->create([
            'tenant_id' => $tenant->id,
            'autopilot_enabled' => true,
            'publishing_enabled' => false,
            'approval_mode' => 'approval_required',
        ]);

        return [$user, $tenant];
    }

    /** @return array{0:SocialAutopilotRun,1:SocialAutopilotStep} */
    private function runFixture(Tenant $tenant): array
    {
        $run = SocialAutopilotRun::query()->create([
            'tenant_id' => $tenant->id,
            'status' => 'running',
            'trigger' => 'test',
            'mode' => 'approval',
            'started_at' => now()->subMinute(),
        ]);

        $sequence = [
            10 => 'instagram_sync',
            15 => 'trend_intelligence',
            20 => 'learning',
            30 => 'director',
            40 => 'campaign',
            50 => 'creator_critic',
            60 => 'calendar',
            70 => 'visual',
            80 => 'approval',
            90 => 'publisher_ready',
        ];

        $trend = null;

        foreach ($sequence as $number => $stage) {
            $step = SocialAutopilotStep::query()->create([
                'tenant_id' => $tenant->id,
                'social_autopilot_run_id' => $run->id,
                'sequence' => $number,
                'stage' => $stage,
                'status' => $stage === 'trend_intelligence'
                    ? 'running'
                    : ($number < 15 ? 'completed' : 'pending'),
                'attempt' => $number <= 15 ? 1 : 0,
                'started_at' => $number <= 15 ? now()->subSeconds(30) : null,
                'completed_at' => $number < 15 ? now()->subSeconds(20) : null,
            ]);

            if ($stage === 'trend_intelligence') {
                $trend = $step;
            }
        }

        return [$run, $trend];
    }
}
