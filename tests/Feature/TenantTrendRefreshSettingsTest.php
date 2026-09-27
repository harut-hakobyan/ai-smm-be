<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Models\User;
use App\Services\Social\ManageTenantTrendRefresh;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class TenantTrendRefreshSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_trend_refresh_defaults_to_auto_every_twelve_hours(): void
    {
        [, $tenant] = $this->fixture();

        $settings = $tenant->settings()->firstOrFail();

        $this->assertTrue($settings->trend_auto_refresh);
        $this->assertSame(12, $settings->trend_refresh_interval_hours);
        $this->assertNull($settings->trend_last_refreshed_at);
    }

    public function test_owner_can_configure_supported_refresh_interval(): void
    {
        [$user, $tenant] = $this->fixture();

        $this->actingAs($user)
            ->putJson('/api/v1/tenants/'.$tenant->slug.'/settings', [
                'trend_auto_refresh' => true,
                'trend_refresh_interval_hours' => 6,
            ])
            ->assertOk()
            ->assertJsonPath('data.trend_auto_refresh', true)
            ->assertJsonPath('data.trend_refresh_interval_hours', 6);
    }

    public function test_unsupported_refresh_interval_is_rejected(): void
    {
        [$user, $tenant] = $this->fixture();

        $this->actingAs($user)
            ->putJson('/api/v1/tenants/'.$tenant->slug.'/settings', [
                'trend_refresh_interval_hours' => 5,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['trend_refresh_interval_hours']);
    }

    public function test_freshness_status_uses_last_successful_refresh(): void
    {
        [, $tenant] = $this->fixture();

        config()->set('social.openai.api_key', 'test-key');
        config()->set('social.openai.trends.enabled', true);

        $tenant->settings()->update([
            'trend_auto_refresh' => true,
            'trend_refresh_interval_hours' => 12,
            'trend_last_refreshed_at' => now()->subHours(6),
            'trend_last_refresh_status' => 'refreshed',
        ]);

        $fresh = app(ManageTenantTrendRefresh::class)->status($tenant);

        $this->assertFalse($fresh['stale']);
        $this->assertNotNull($fresh['next_refresh_at']);

        $tenant->settings()->update([
            'trend_last_refreshed_at' => now()->subHours(13),
        ]);

        $stale = app(ManageTenantTrendRefresh::class)->status($tenant);

        $this->assertTrue($stale['stale']);
    }

    /** @return array{0:User,1:Tenant} */
    private function fixture(): array
    {
        $user = User::query()->create([
            'name' => 'Trend Owner',
            'email' => 'trend-settings-'.uniqid().'@example.com',
            'password' => 'password-1234',
        ]);

        $tenant = Tenant::query()->create([
            'name' => 'Trend Settings',
            'slug' => 'trend-settings-'.uniqid(),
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

        return [$user, $tenant];
    }
}
