<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class TenantStoryVisualSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_enable_ai_story_enhance_for_autopilot(): void
    {
        [$user, $tenant] = $this->fixture();

        $this->actingAs($user)
            ->putJson('/api/v1/tenants/'.$tenant->slug.'/settings', [
                'allow_ai_story_images' => true,
                'story_visual_mode' => 'ai_enhance',
            ])
            ->assertOk()
            ->assertJsonPath('data.allow_ai_story_images', true)
            ->assertJsonPath('data.story_visual_mode', 'ai_enhance');

        $settings = $tenant->settings()->firstOrFail();

        $this->assertTrue($settings->allow_ai_story_images);
        $this->assertSame('ai_enhance', $settings->story_visual_mode);
    }

    public function test_disabling_ai_story_images_forces_smart_real_media(): void
    {
        [$user, $tenant] = $this->fixture();

        $tenant->settings()->update([
            'allow_ai_story_images' => true,
            'story_visual_mode' => 'ai_full_creative',
        ]);

        $this->actingAs($user)
            ->putJson('/api/v1/tenants/'.$tenant->slug.'/settings', [
                'allow_ai_story_images' => false,
                'story_visual_mode' => 'ai_full_creative',
            ])
            ->assertOk()
            ->assertJsonPath('data.allow_ai_story_images', false)
            ->assertJsonPath('data.story_visual_mode', 'smart_real_media');

        $settings = $tenant->settings()->firstOrFail();

        $this->assertFalse($settings->allow_ai_story_images);
        $this->assertSame('smart_real_media', $settings->story_visual_mode);
    }

    public function test_disabling_all_ai_images_forces_story_ai_off(): void
    {
        [$user, $tenant] = $this->fixture();

        $tenant->settings()->update([
            'allow_ai_images' => true,
            'allow_ai_story_images' => true,
            'story_visual_mode' => 'ai_full_creative',
        ]);

        $this->actingAs($user)
            ->putJson('/api/v1/tenants/'.$tenant->slug.'/settings', [
                'allow_ai_images' => false,
            ])
            ->assertOk()
            ->assertJsonPath('data.allow_ai_images', false)
            ->assertJsonPath('data.allow_ai_story_images', false)
            ->assertJsonPath('data.story_visual_mode', 'smart_real_media');

        $settings = $tenant->settings()->firstOrFail();

        $this->assertFalse($settings->allow_ai_images);
        $this->assertFalse($settings->allow_ai_story_images);
        $this->assertSame('smart_real_media', $settings->story_visual_mode);
    }

    public function test_enabling_story_ai_also_enables_global_image_ai(): void
    {
        [$user, $tenant] = $this->fixture();

        $tenant->settings()->update([
            'allow_ai_images' => false,
            'allow_ai_story_images' => false,
            'story_visual_mode' => 'smart_real_media',
        ]);

        $this->actingAs($user)
            ->putJson('/api/v1/tenants/'.$tenant->slug.'/settings', [
                'allow_ai_story_images' => true,
                'story_visual_mode' => 'ai_enhance',
            ])
            ->assertOk()
            ->assertJsonPath('data.allow_ai_images', true)
            ->assertJsonPath('data.allow_ai_story_images', true)
            ->assertJsonPath('data.story_visual_mode', 'ai_enhance');
    }

    public function test_invalid_story_visual_mode_is_rejected(): void
    {
        [$user, $tenant] = $this->fixture();

        $this->actingAs($user)
            ->putJson('/api/v1/tenants/'.$tenant->slug.'/settings', [
                'story_visual_mode' => 'unlimited_magic',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['story_visual_mode']);
    }

    /** @return array{0:User,1:Tenant} */
    private function fixture(): array
    {
        $user = User::query()->create([
            'name' => 'Owner',
            'email' => 'story-settings-'.uniqid().'@example.com',
            'password' => 'password-1234',
        ]);

        $tenant = Tenant::query()->create([
            'name' => 'Story Settings',
            'slug' => 'story-settings-'.uniqid(),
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