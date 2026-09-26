<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RunManualContentCreationJob;
use App\Models\BusinessProfile;
use App\Models\SmmDirectorRun;
use App\Models\SocialContentGenerationRun;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

final class ManualContentCreateTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_queue_autopilot_quality_manual_story(): void
    {
        Bus::fake();
        [$user, $tenant, $director] = $this->fixture('manual-story');
        $this->enableGeneration();

        $response = $this->actingAs($user)->postJson(
            '/api/v1/tenants/'.$tenant->slug.'/manual-content',
            [
                'content_type' => 'story',
                'topic' => 'Show today\'s flower arrangement in an elegant way',
                'goal' => 'Increase replies and product interest',
                'language' => 'en',
                'target_audience' => 'People looking for a thoughtful flower gift',
                'funnel_stage' => 'consideration',
                'cta' => 'Send us a message',
                'story_overlay_mode' => 'poll',
                'story_rendering_mode' => 'ai_full_creative',
                'image_generation_provider' => 'gemini',
                'image_generation_model' => 'gemini-3.1-flash-image',
                'allow_ai_images' => true,
                'allow_ai_story_images' => true,
                'story_visual_mode' => 'ai_full_creative',
                'generation_mode' => 'autopilot_like',
                'use_latest_director_context' => true,
                'post_generation_action' => 'approval',
            ],
        );

        $response
            ->assertStatus(202)
            ->assertJsonPath('data.status', 'queued')
            ->assertJsonPath('data.content_type', 'story')
            ->assertJsonPath('data.generation_mode', 'autopilot_like')
            ->assertJsonPath('data.story_overlay_mode', 'poll')
            ->assertJsonPath('data.story_rendering_mode', 'ai_full_creative')
            ->assertJsonPath('data.image_generation_provider', 'gemini')
            ->assertJsonPath('data.image_generation_model', 'gemini-3.1-flash-image')
            ->assertJsonPath('data.allow_ai_images', true)
            ->assertJsonPath('data.allow_ai_story_images', true)
            ->assertJsonPath('data.story_visual_mode', 'ai_full_creative')
            ->assertJsonPath('data.post_generation_action', 'approval');

        $run = SocialContentGenerationRun::query()->latest('id')->firstOrFail();

        $this->assertSame($tenant->id, $run->tenant_id);
        $this->assertSame($director->id, $run->smm_director_run_id);
        $this->assertSame('manual_create', $run->request['trigger'] ?? null);
        $this->assertSame('poll', $run->request['story_overlay_mode'] ?? null);
        $this->assertSame(
            'ai_full_creative',
            $run->request['story_rendering_mode'] ?? null,
        );
        $this->assertSame(
            'gemini',
            $run->request['image_generation_provider'] ?? null,
        );
        $this->assertSame(
            'gemini-3.1-flash-image',
            $run->request['image_generation_model'] ?? null,
        );
        $this->assertTrue((bool) ($run->request['allow_ai_images'] ?? false));
        $this->assertTrue((bool) ($run->request['allow_ai_story_images'] ?? false));
        $this->assertSame(
            'ai_full_creative',
            $run->request['story_visual_mode'] ?? null,
        );
        $this->assertSame('story', $run->request['manual_direction']['content_type'] ?? null);
        $this->assertSame(
            'Show today\'s flower arrangement in an elegant way',
            $run->request['manual_direction']['topic'] ?? null,
        );

        Bus::assertDispatched(
            RunManualContentCreationJob::class,
            static fn (RunManualContentCreationJob $job): bool =>
                $job->tenantId === $tenant->id
                && $job->generationRunId === $run->id,
        );
    }

    public function test_manual_story_can_disable_ai_image_editing(): void
    {
        Bus::fake();
        [$user, $tenant] = $this->fixture('manual-real-media-only');
        $this->enableGeneration();

        $response = $this->actingAs($user)->postJson(
            '/api/v1/tenants/'.$tenant->slug.'/manual-content',
            [
                'content_type' => 'story',
                'topic' => 'Use a real bouquet photo without AI image edits',
                'language' => 'en',
                'story_rendering_mode' => 'ai_full_creative',
                'allow_ai_images' => false,
                'post_generation_action' => 'draft',
            ],
        );

        $response
            ->assertStatus(202)
            ->assertJsonPath('data.allow_ai_images', false)
            ->assertJsonPath('data.allow_ai_story_images', false)
            ->assertJsonPath('data.story_visual_mode', 'smart_real_media')
            ->assertJsonPath('data.story_rendering_mode', 'system');

        $run = SocialContentGenerationRun::query()->latest('id')->firstOrFail();

        $this->assertFalse((bool) ($run->request['allow_ai_images'] ?? true));
        $this->assertFalse(
            (bool) ($run->request['allow_ai_story_images'] ?? true),
        );
        $this->assertSame(
            'smart_real_media',
            $run->request['story_visual_mode'] ?? null,
        );
        $this->assertSame(
            'system',
            $run->request['story_rendering_mode'] ?? null,
        );

        Bus::assertDispatched(RunManualContentCreationJob::class);
    }

    public function test_manual_story_can_enable_ai_enhance_without_full_creative(): void
    {
        Bus::fake();
        [$user, $tenant] = $this->fixture('manual-ai-enhance');
        $this->enableGeneration();

        $response = $this->actingAs($user)->postJson(
            '/api/v1/tenants/'.$tenant->slug.'/manual-content',
            [
                'content_type' => 'story',
                'topic' => 'Enhance the selected real bouquet only if needed',
                'language' => 'en',
                'allow_ai_images' => true,
                'allow_ai_story_images' => true,
                'story_visual_mode' => 'ai_enhance',
                'story_rendering_mode' => 'ai_full_creative',
                'post_generation_action' => 'draft',
            ],
        );

        $response
            ->assertStatus(202)
            ->assertJsonPath('data.allow_ai_story_images', true)
            ->assertJsonPath('data.story_visual_mode', 'ai_enhance')
            ->assertJsonPath('data.story_rendering_mode', 'system');

        $run = SocialContentGenerationRun::query()->latest('id')->firstOrFail();

        $this->assertTrue(
            (bool) ($run->request['allow_ai_story_images'] ?? false),
        );
        $this->assertSame(
            'ai_enhance',
            $run->request['story_visual_mode'] ?? null,
        );
        $this->assertSame(
            'system',
            $run->request['story_rendering_mode'] ?? null,
        );
    }

    public function test_invalid_image_provider_model_pair_is_rejected(): void
    {
        Bus::fake();
        [$user, $tenant] = $this->fixture('manual-invalid-image-model');
        $this->enableGeneration();

        $this->actingAs($user)
            ->postJson('/api/v1/tenants/'.$tenant->slug.'/manual-content', [
                'content_type' => 'story',
                'topic' => 'Create a bouquet Story',
                'language' => 'en',
                'image_generation_provider' => 'gemini',
                'image_generation_model' => 'gpt-image-2.5-sunburst',
            ])
            ->assertStatus(422)
            ->assertJsonPath(
                'message',
                'Unsupported image generation provider/model combination.',
            );

        Bus::assertNotDispatched(RunManualContentCreationJob::class);
    }

    public function test_invalid_story_rendering_mode_is_rejected(): void
    {
        Bus::fake();
        [$user, $tenant] = $this->fixture('manual-invalid-rendering');
        $this->enableGeneration();

        $this->actingAs($user)
            ->postJson('/api/v1/tenants/'.$tenant->slug.'/manual-content', [
                'content_type' => 'story',
                'topic' => 'Create a bouquet Story',
                'language' => 'en',
                'story_rendering_mode' => 'magic-renderer',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['story_rendering_mode']);

        Bus::assertNotDispatched(RunManualContentCreationJob::class);
    }

    public function test_invalid_story_overlay_mode_is_rejected(): void
    {
        Bus::fake();
        [$user, $tenant] = $this->fixture('manual-invalid-overlay');
        $this->enableGeneration();

        $this->actingAs($user)
            ->postJson('/api/v1/tenants/'.$tenant->slug.'/manual-content', [
                'content_type' => 'story',
                'topic' => 'Create a bouquet Story',
                'language' => 'en',
                'story_overlay_mode' => 'fake-sticker-mode',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['story_overlay_mode']);

        Bus::assertNotDispatched(RunManualContentCreationJob::class);
    }

    public function test_video_story_is_rejected_without_usable_source_video(): void
    {
        Bus::fake();
        [$user, $tenant] = $this->fixture('manual-video-story');
        $this->enableGeneration();

        $this->actingAs($user)
            ->postJson('/api/v1/tenants/'.$tenant->slug.'/manual-content', [
                'content_type' => 'story_video',
                'topic' => 'Create a short behind-the-scenes Story',
                'language' => 'en',
                'generation_mode' => 'autopilot_like',
                'post_generation_action' => 'draft',
            ])
            ->assertStatus(422)
            ->assertJsonPath(
                'message',
                'The selected content format is not currently generatable for this tenant.',
            );

        Bus::assertNotDispatched(RunManualContentCreationJob::class);
    }

    public function test_non_owner_cannot_create_manual_content(): void
    {
        Bus::fake();
        [$owner, $tenant] = $this->fixture('manual-permission');
        $this->enableGeneration();

        $viewer = User::query()->create([
            'name' => 'Viewer',
            'email' => 'viewer-'.uniqid().'@example.com',
            'password' => 'password-1234',
        ]);
        $tenant->users()->attach($viewer->id, ['role' => 'viewer']);

        $this->actingAs($viewer)
            ->postJson('/api/v1/tenants/'.$tenant->slug.'/manual-content', [
                'content_type' => 'story',
                'topic' => 'Unauthorized Story',
                'language' => 'en',
            ])
            ->assertForbidden();

        $this->assertNotNull($owner);
        Bus::assertNotDispatched(RunManualContentCreationJob::class);
    }

    /** @return array{0:User,1:Tenant,2:SmmDirectorRun} */
    private function fixture(string $slug): array
    {
        $user = User::query()->create([
            'name' => 'Owner',
            'email' => $slug.'-'.uniqid().'@example.com',
            'password' => 'password-1234',
        ]);

        $tenant = Tenant::query()->create([
            'name' => ucfirst($slug),
            'slug' => $slug.'-'.uniqid(),
            'status' => 'active',
            'timezone' => 'Asia/Yerevan',
        ]);
        $tenant->users()->attach($user->id, ['role' => 'owner']);

        BusinessProfile::query()->create([
            'tenant_id' => $tenant->id,
            'business_name' => ucfirst($slug),
            'description' => 'A test business with verified profile context.',
            'brand_tone' => 'Helpful and professional.',
            'languages' => ['en'],
            'goals' => ['engagement'],
        ]);

        TenantSetting::query()->create([
            'tenant_id' => $tenant->id,
            'autopilot_enabled' => false,
            'publishing_enabled' => false,
            'approval_mode' => 'approval_required',
        ]);

        $director = SmmDirectorRun::query()->create([
            'tenant_id' => $tenant->id,
            'status' => 'completed',
            'request' => ['trigger' => 'test'],
            'result' => [
                'status' => 'ready',
                'confidence' => 'medium',
                'summary' => 'Use helpful, varied Instagram content.',
                'priorities' => ['Useful content'],
                'recommendations' => [],
            ],
            'completed_at' => now(),
        ]);

        return [$user, $tenant, $director];
    }

    private function enableGeneration(): void
    {
        config()->set('social.openai.api_key', 'test-openai-key');
        config()->set('social.openai.creator.enabled', true);
        config()->set('social.openai.critic.enabled', true);
        config()->set('social.openai.visual.enabled', true);
    }
}
