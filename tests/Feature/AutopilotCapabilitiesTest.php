<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\SocialConnection;
use App\Models\SocialSourceAsset;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Services\Social\AnalyzeTenantSourceVideo;
use App\Services\Social\ResolveTenantSmmCapabilities;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class AutopilotCapabilitiesTest extends TestCase
{
    use RefreshDatabase;

    public function test_manual_mode_when_autopilot_is_disabled(): void
    {
        $tenant = $this->tenant('manual');
        $this->connectInstagram($tenant);

        TenantSetting::query()->create([
            'tenant_id' => $tenant->id,
            'autopilot_enabled' => false,
            'publishing_enabled' => true,
            'approval_mode' => 'auto_publish',
        ]);

        config()->set('social.publish_enabled', true);

        $resolved = app(ResolveTenantSmmCapabilities::class)->resolve($tenant);

        $this->assertSame('manual', $resolved['mode']);
        $this->assertFalse($resolved['automatic_approval_allowed']);
        $this->assertFalse($resolved['automatic_publishing_allowed']);
        $this->assertTrue($resolved['approved_publishing_allowed']);
        $this->assertSame('manual', $resolved['stop_after']);
    }

    public function test_draft_mode_stops_before_approval(): void
    {
        $tenant = $this->tenant('draft');
        $this->connectInstagram($tenant);

        TenantSetting::query()->create([
            'tenant_id' => $tenant->id,
            'autopilot_enabled' => true,
            'publishing_enabled' => true,
            'approval_mode' => 'draft',
        ]);

        config()->set('social.publish_enabled', true);

        $resolved = app(ResolveTenantSmmCapabilities::class)->resolve($tenant);

        $this->assertSame('draft', $resolved['mode']);
        $this->assertFalse($resolved['human_approval_required']);
        $this->assertFalse($resolved['automatic_approval_allowed']);
        $this->assertFalse($resolved['automatic_publishing_allowed']);
        $this->assertSame('visual_review', $resolved['stop_after']);
    }

    public function test_approval_mode_requires_human_approval(): void
    {
        $tenant = $this->tenant('approval');
        $this->connectInstagram($tenant);

        TenantSetting::query()->create([
            'tenant_id' => $tenant->id,
            'autopilot_enabled' => true,
            'publishing_enabled' => true,
            'approval_mode' => 'approval_required',
        ]);

        config()->set('social.publish_enabled', true);

        $resolved = app(ResolveTenantSmmCapabilities::class)->resolve($tenant);

        $this->assertSame('approval', $resolved['mode']);
        $this->assertTrue($resolved['human_approval_required']);
        $this->assertFalse($resolved['automatic_approval_allowed']);
        $this->assertFalse($resolved['automatic_publishing_allowed']);
        $this->assertSame('human_approval', $resolved['stop_after']);
    }

    public function test_autopilot_mode_still_respects_global_publish_kill_switch(): void
    {
        $tenant = $this->tenant('autopilot');
        $this->connectInstagram($tenant);

        TenantSetting::query()->create([
            'tenant_id' => $tenant->id,
            'autopilot_enabled' => true,
            'publishing_enabled' => true,
            'approval_mode' => 'auto_publish',
        ]);

        config()->set('social.publish_enabled', false);

        $blocked = app(ResolveTenantSmmCapabilities::class)->resolve($tenant);

        $this->assertSame('autopilot', $blocked['mode']);
        $this->assertTrue($blocked['automatic_approval_allowed']);
        $this->assertFalse($blocked['approved_publishing_allowed']);
        $this->assertFalse($blocked['automatic_publishing_allowed']);

        config()->set('social.publish_enabled', true);

        $allowed = app(ResolveTenantSmmCapabilities::class)->resolve($tenant);

        $this->assertTrue($allowed['approved_publishing_allowed']);
        $this->assertTrue($allowed['automatic_publishing_allowed']);
        $this->assertSame('publish', $allowed['stop_after']);
    }

    public function test_autopilot_readiness_reports_missing_required_stages(): void
    {
        $tenant = $this->tenant('preflight');

        TenantSetting::query()->create([
            'tenant_id' => $tenant->id,
            'autopilot_enabled' => true,
            'publishing_enabled' => false,
            'approval_mode' => 'approval_required',
        ]);

        config()->set('social.openai.api_key', 'test-openai-key');
        config()->set('social.openai.director.enabled', true);
        config()->set('social.openai.revenue.enabled', true);
        config()->set('social.openai.creator.enabled', true);
        config()->set('social.openai.critic.enabled', true);
        config()->set('social.openai.visual.enabled', true);

        $resolver = app(ResolveTenantSmmCapabilities::class);

        $blocked = $resolver->resolve($tenant);

        $this->assertSame([
            'instagram_sync',
            'revenue_intelligence',
            'director',
            'creator',
            'critic',
            'calendar',
            'visual_creator',
            'visual_critic',
            'approval_gate',
        ], $blocked['required_autopilot_stages']);
        $this->assertSame(
            ['instagram_sync'],
            $blocked['missing_autopilot_stages'],
        );
        $this->assertFalse($blocked['autopilot_ready']);

        $this->connectInstagram($tenant);

        $ready = $resolver->resolve($tenant);

        $this->assertSame([], $ready['missing_autopilot_stages']);
        $this->assertTrue($ready['autopilot_ready']);
    }

    public function test_reel_generation_requires_a_usable_source_video(): void
    {
        $tenant = $this->tenant('reel-ready');

        TenantSetting::query()->create([
            'tenant_id' => $tenant->id,
            'autopilot_enabled' => false,
            'publishing_enabled' => false,
            'approval_mode' => 'approval_required',
        ]);

        $resolver = app(ResolveTenantSmmCapabilities::class);

        $withoutVideo = $resolver->resolve($tenant);

        $this->assertFalse(
            $withoutVideo['content_generation']['reel_generation_available'],
        );
        $this->assertTrue(
            $withoutVideo['content_generation']['carousel_generation_available'],
        );
        $this->assertTrue(
            $withoutVideo['content_generation']['story_generation_available'],
        );
        $this->assertFalse(
            $withoutVideo['content_generation']['story_video_generation_available'],
        );
        $this->assertSame(
            ['photo', 'carousel', 'story'],
            $withoutVideo['content_generation']['generatable_content_types'],
        );

        SocialSourceAsset::query()->create([
            'tenant_id' => $tenant->id,
            'status' => 'active',
            'asset_type' => 'video',
            'source_type' => 'upload',
            'disk' => 'local',
            'path' => 'tests/reel-ready/source.mp4',
            'original_name' => 'source.mp4',
            'mime_type' => 'video/mp4',
            'bytes' => 1024,
            'width' => 1080,
            'height' => 1920,
            'duration_ms' => 8000,
            'orientation' => 'vertical',
            'tags' => [],
            'metadata' => [
                'video_profile' => [
                    'profile_version' => AnalyzeTenantSourceVideo::PROFILE_VERSION,
                    'confidence' => 'high',
                ],
            ],
        ]);

        $withVideo = $resolver->resolve($tenant);

        $this->assertTrue(
            $withVideo['content_generation']['reel_generation_available'],
        );
        $this->assertTrue(
            $withVideo['content_generation']['story_video_generation_available'],
        );
        $this->assertSame(
            1,
            $withVideo['content_generation']['usable_reel_sources'],
        );
        $this->assertSame(
            ['photo', 'carousel', 'story', 'story_video', 'reel'],
            $withVideo['content_generation']['generatable_content_types'],
        );
    }

    public function test_tenant_agent_overrides_disable_agents_without_bypassing_safety(): void
    {
        $tenant = $this->tenant('agent-controls');
        $this->connectInstagram($tenant);

        TenantSetting::query()->create([
            'tenant_id' => $tenant->id,
            'autopilot_enabled' => true,
            'publishing_enabled' => true,
            'approval_mode' => 'auto_publish',
            'agent_overrides' => [
                'director' => false,
                'publisher' => true,
            ],
        ]);

        config()->set('social.openai.api_key', 'test-openai-key');
        config()->set('social.openai.director.enabled', true);
        config()->set('social.publish_enabled', false);

        $resolved = app(ResolveTenantSmmCapabilities::class)->resolve($tenant);

        $this->assertFalse($resolved['stages']['director']);
        $this->assertFalse($resolved['stages']['publisher']);
        $this->assertFalse($resolved['automatic_publishing_allowed']);
        $this->assertContains('director', $resolved['missing_autopilot_stages']);
    }

    private function connectInstagram(Tenant $tenant): void
    {
        config()->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));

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
