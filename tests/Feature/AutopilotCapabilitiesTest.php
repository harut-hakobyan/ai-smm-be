<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\SocialConnection;
use App\Models\Tenant;
use App\Models\TenantSetting;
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
