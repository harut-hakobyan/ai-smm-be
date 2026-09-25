<?php
declare(strict_types=1);

namespace Tests\Feature;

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
