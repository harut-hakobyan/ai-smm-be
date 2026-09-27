<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class TenantCriticSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_critic_auto_mode_is_enabled_by_default(): void
    {
        [, $tenant] = $this->fixture();

        $settings = $tenant->settings()->firstOrFail();

        $this->assertTrue($settings->critic_auto_mode);
        $this->assertSame(85, $settings->critic_approval_threshold);
        $this->assertSame(1, $settings->critic_max_revisions);
    }

    public function test_owner_can_configure_custom_critic_policy(): void
    {
        [$user, $tenant] = $this->fixture();

        $this->actingAs($user)
            ->putJson('/api/v1/tenants/'.$tenant->slug.'/settings', [
                'critic_auto_mode' => false,
                'critic_approval_threshold' => 95,
                'critic_max_revisions' => 2,
            ])
            ->assertOk()
            ->assertJsonPath('data.critic_auto_mode', false)
            ->assertJsonPath('data.critic_approval_threshold', 95)
            ->assertJsonPath('data.critic_max_revisions', 2);
    }

    public function test_critic_policy_ranges_are_validated(): void
    {
        [$user, $tenant] = $this->fixture();

        $this->actingAs($user)
            ->putJson('/api/v1/tenants/'.$tenant->slug.'/settings', [
                'critic_approval_threshold' => 101,
                'critic_max_revisions' => 4,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors([
                'critic_approval_threshold',
                'critic_max_revisions',
            ]);
    }

    /** @return array{0:User,1:Tenant} */
    private function fixture(): array
    {
        $user = User::query()->create([
            'name' => 'Critic Owner',
            'email' => 'critic-settings-'.uniqid().'@example.com',
            'password' => 'password-1234',
        ]);

        $tenant = Tenant::query()->create([
            'name' => 'Critic Settings',
            'slug' => 'critic-settings-'.uniqid(),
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