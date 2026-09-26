<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\PublishInstagramPublicationJob;
use App\Models\SmmDirectorRun;
use App\Models\SocialConnection;
use App\Models\SocialContentCalendarItem;
use App\Models\SocialContentCalendarPlan;
use App\Models\SocialContentDraft;
use App\Models\SocialContentGenerationRun;
use App\Models\SocialPublication;
use App\Models\SocialVisualAsset;
use App\Models\SocialVisualGenerationRun;
use App\Models\Tenant;
use App\Models\TenantSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use Tests\TestCase;

final class StoryPublicationDispatchTest extends TestCase
{
    use RefreshDatabase;

    public function test_due_approved_vertical_story_is_dispatched(): void
    {
        Bus::fake();
        config()->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        config()->set('social.publish_enabled', true);

        $fixture = $this->fixture('story-ready', 1080, 1920);

        $this->artisan('social:publish-due')
            ->expectsOutput('Dispatched 1 Instagram publication job(s).')
            ->assertExitCode(0);

        $publication = SocialPublication::query()
            ->where('calendar_item_id', $fixture['item']->id)
            ->firstOrFail();

        $this->assertSame('pending', $publication->status);
        $this->assertSame($fixture['draft']->id, $publication->locked_draft_id);
        $this->assertSame($fixture['visual']->id, $publication->locked_visual_asset_id);

        Bus::assertDispatched(
            PublishInstagramPublicationJob::class,
            static fn (PublishInstagramPublicationJob $job): bool =>
                $job->tenantId === $fixture['tenant']->id
                && $job->publicationId === $publication->id,
        );
    }

    public function test_due_approved_vertical_video_story_is_dispatched(): void
    {
        Bus::fake();
        config()->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        config()->set('social.publish_enabled', true);

        $fixture = $this->fixture(
            'story-video-ready',
            1080,
            1920,
            'story_video',
            'video',
            'story_video',
            'video/mp4',
            'mp4',
        );

        $this->artisan('social:publish-due')
            ->expectsOutput('Dispatched 1 Instagram publication job(s).')
            ->assertExitCode(0);

        $publication = SocialPublication::query()
            ->where('calendar_item_id', $fixture['item']->id)
            ->firstOrFail();

        $this->assertSame('pending', $publication->status);
        $this->assertSame($fixture['draft']->id, $publication->locked_draft_id);
        $this->assertSame($fixture['visual']->id, $publication->locked_visual_asset_id);

        Bus::assertDispatched(
            PublishInstagramPublicationJob::class,
            static fn (PublishInstagramPublicationJob $job): bool =>
                $job->tenantId === $fixture['tenant']->id
                && $job->publicationId === $publication->id,
        );
    }

    public function test_horizontal_story_visual_is_not_dispatched(): void
    {
        Bus::fake();
        config()->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        config()->set('social.publish_enabled', true);

        $fixture = $this->fixture('story-horizontal', 1920, 1080);

        $this->artisan('social:publish-due')
            ->expectsOutput('Dispatched 0 Instagram publication job(s).')
            ->assertExitCode(0);

        $this->assertDatabaseMissing('social_publications', [
            'calendar_item_id' => $fixture['item']->id,
        ]);

        Bus::assertNotDispatched(PublishInstagramPublicationJob::class);
    }

    /**
     * @return array{
     *   tenant:Tenant,
     *   draft:SocialContentDraft,
     *   item:SocialContentCalendarItem,
     *   visual:SocialVisualAsset
     * }
     */
    private function fixture(
        string $slug,
        int $width,
        int $height,
        string $contentType = 'story',
        string $assetType = 'image',
        string $purpose = 'story_image',
        string $mimeType = 'image/jpeg',
        string $extension = 'jpg',
    ): array
    {
        $tenant = Tenant::query()->create([
            'name' => ucfirst($slug),
            'slug' => $slug,
            'status' => 'active',
            'timezone' => 'Asia/Yerevan',
        ]);

        TenantSetting::query()->create([
            'tenant_id' => $tenant->id,
            'autopilot_enabled' => true,
            'publishing_enabled' => true,
            'approval_mode' => 'auto_publish',
        ]);

        SocialConnection::query()->create([
            'tenant_id' => $tenant->id,
            'platform' => 'instagram',
            'account_id' => 'ig-'.$tenant->id,
            'username' => 'tenant_'.$tenant->id,
            'access_token' => 'test-token',
            'scopes' => ['instagram_business_content_publish'],
            'status' => 'active',
            'connected_at' => now(),
            'token_expires_at' => now()->addDay(),
        ]);

        $director = SmmDirectorRun::query()->create([
            'tenant_id' => $tenant->id,
            'status' => 'completed',
            'request' => ['trigger' => 'test'],
            'result' => [
                'status' => 'ready',
                'confidence' => 'medium',
                'recommendations' => [],
            ],
            'completed_at' => now(),
        ]);

        $generation = SocialContentGenerationRun::query()->create([
            'tenant_id' => $tenant->id,
            'smm_director_run_id' => $director->id,
            'status' => 'completed',
            'request' => ['trigger' => 'test'],
            'result' => ['approved' => 1],
            'completed_at' => now(),
        ]);

        $draft = SocialContentDraft::query()->create([
            'tenant_id' => $tenant->id,
            'smm_director_run_id' => $director->id,
            'generation_run_id' => $generation->id,
            'draft_group_uuid' => (string) Str::uuid(),
            'version' => 1,
            'status' => 'approved',
            'language' => 'en',
            'content_type' => $contentType,
            'funnel_stage' => 'discovery',
            'target_audience' => 'prospective customers',
            'content_pillar' => 'engagement',
            'angle' => 'short supporting moment',
            'hook' => 'A quick look',
            'headline' => 'Story moment',
            'caption' => 'A concise verified Story concept.',
            'cta' => 'Learn more',
            'hashtags' => [],
            'visual_brief' => 'Vertical editorial Story creative with safe space.',
            'source_snapshot' => [],
            'approved_at' => now(),
        ]);

        $plan = SocialContentCalendarPlan::query()->create([
            'tenant_id' => $tenant->id,
            'smm_director_run_id' => $director->id,
            'generation_run_id' => $generation->id,
            'status' => 'active',
            'timezone' => $tenant->timezone,
            'starts_on' => now()->subDay()->toDateString(),
            'ends_on' => now()->addDays(7)->toDateString(),
            'recommended_posts_per_week' => 3,
            'planned_items' => 1,
            'confidence' => 'medium',
            'rationale' => 'Story dispatch test.',
            'evidence' => [],
            'planning_snapshot' => [],
            'planned_at' => now(),
        ]);

        $item = SocialContentCalendarItem::query()->create([
            'tenant_id' => $tenant->id,
            'calendar_plan_id' => $plan->id,
            'social_content_draft_id' => $draft->id,
            'sequence' => 1,
            'planned_for' => now()->subMinute(),
            'status' => 'scheduled',
            'approval_status' => 'approved',
            'locked_draft_id' => $draft->id,
            'approved_at' => now()->subMinutes(2),
            'ready_to_publish_at' => now()->subMinutes(2),
            'slot_source' => 'baseline',
            'slot_confidence' => 'low',
            'rationale' => 'Story dispatch slot.',
            'evidence' => [],
        ]);

        $visualRun = SocialVisualGenerationRun::query()->create([
            'tenant_id' => $tenant->id,
            'calendar_plan_id' => $plan->id,
            'status' => 'completed',
            'request' => ['trigger' => 'test'],
            'result' => ['approved' => 1],
            'completed_at' => now(),
        ]);

        $visual = SocialVisualAsset::query()->create([
            'tenant_id' => $tenant->id,
            'visual_generation_run_id' => $visualRun->id,
            'calendar_item_id' => $item->id,
            'social_content_draft_id' => $draft->id,
            'asset_group_uuid' => (string) Str::uuid(),
            'version' => 1,
            'status' => 'approved',
            'asset_type' => $assetType,
            'purpose' => $purpose,
            'disk' => 'local',
            'path' => 'tests/'.$slug.'/story.'.$extension,
            'mime_type' => $mimeType,
            'width' => $width,
            'height' => $height,
            'bytes' => 2048,
            'model' => 'test-model',
            'prompt_hash' => hash('sha256', $slug),
            'metadata' => [
                'content_type' => $contentType,
                'purpose' => $purpose,
            ],
            'generated_at' => now(),
            'approved_at' => now(),
        ]);

        $item->forceFill([
            'locked_visual_asset_id' => $visual->id,
        ])->save();

        return compact('tenant', 'draft', 'item', 'visual');
    }
}
