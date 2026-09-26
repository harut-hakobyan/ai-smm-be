<?php
declare(strict_types=1);

namespace Tests\Feature;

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
use App\Services\Social\PublishInstagramStory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class StoryPublisherTest extends TestCase
{
    use RefreshDatabase;

    public function test_story_publisher_creates_stories_container_and_publishes_it(): void
    {
        config()->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        config()->set('app.url', 'https://api.example.test');
        config()->set('social.publish_enabled', true);
        config()->set('social.instagram.graph_base_url', 'https://graph.instagram.test');
        config()->set('social.instagram.graph_version', '');

        $publication = $this->publication();

        Http::fakeSequence()
            ->push(['id' => 'story-container-1'], 200)
            ->push(['status_code' => 'FINISHED'], 200)
            ->push(['id' => 'story-media-1'], 200)
            ->push([
                'id' => 'story-media-1',
                'permalink' => 'https://www.instagram.com/stories/example/1/',
                'timestamp' => now()->toIso8601String(),
            ], 200);

        $result = app(PublishInstagramStory::class)->publish($publication);

        $this->assertSame('published', $result->status);
        $this->assertSame('story-media-1', $result->instagram_media_id);
        $this->assertNotNull($result->published_at);
        $this->assertSame(
            'published',
            $result->calendarItem()->value('status'),
        );

        Http::assertSent(function (Request $request): bool {
            if ($request->method() !== 'POST'
                || $request->url() !== 'https://graph.instagram.test/ig-story/media') {
                return false;
            }

            return $request['media_type'] === 'STORIES'
                && is_string($request['image_url'] ?? null)
                && str_contains((string) $request['image_url'], '/publish-assets/')
                && ! isset($request['caption']);
        });
    }

    public function test_video_story_publisher_uses_video_url_and_stories_media_type(): void
    {
        config()->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        config()->set('app.url', 'https://api.example.test');
        config()->set('social.publish_enabled', true);
        config()->set('social.instagram.graph_base_url', 'https://graph.instagram.test');
        config()->set('social.instagram.graph_version', '');

        $publication = $this->publication(
            contentType: 'story_video',
            assetType: 'video',
            purpose: 'story_video',
            mimeType: 'video/mp4',
            extension: 'mp4',
        );

        Http::fakeSequence()
            ->push(['id' => 'story-video-container-1'], 200)
            ->push(['status_code' => 'FINISHED'], 200)
            ->push(['id' => 'story-video-media-1'], 200)
            ->push([
                'id' => 'story-video-media-1',
                'permalink' => 'https://www.instagram.com/stories/example/2/',
                'timestamp' => now()->toIso8601String(),
            ], 200);

        $result = app(PublishInstagramStory::class)->publish($publication);

        $this->assertSame('published', $result->status);
        $this->assertSame('story-video-media-1', $result->instagram_media_id);

        Http::assertSent(function (Request $request): bool {
            if ($request->method() !== 'POST'
                || $request->url() !== 'https://graph.instagram.test/ig-story/media') {
                return false;
            }

            return $request['media_type'] === 'STORIES'
                && is_string($request['video_url'] ?? null)
                && str_contains((string) $request['video_url'], '/publish-assets/')
                && ! isset($request['image_url'])
                && ! isset($request['caption']);
        });
    }

    private function publication(
        string $contentType = 'story',
        string $assetType = 'image',
        string $purpose = 'story_image',
        string $mimeType = 'image/jpeg',
        string $extension = 'jpg',
    ): SocialPublication
    {
        $tenant = Tenant::query()->create([
            'name' => 'Story Publisher',
            'slug' => 'story-publisher',
            'status' => 'active',
            'timezone' => 'Asia/Yerevan',
        ]);

        TenantSetting::query()->create([
            'tenant_id' => $tenant->id,
            'autopilot_enabled' => true,
            'publishing_enabled' => true,
            'approval_mode' => 'auto_publish',
        ]);

        $connection = SocialConnection::query()->create([
            'tenant_id' => $tenant->id,
            'platform' => 'instagram',
            'account_id' => 'ig-story',
            'username' => 'story_account',
            'access_token' => 'story-token',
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
            'headline' => 'Story',
            'caption' => 'Internal Story planning copy.',
            'hashtags' => [],
            'source_snapshot' => [],
            'approved_at' => now(),
        ]);

        $plan = SocialContentCalendarPlan::query()->create([
            'tenant_id' => $tenant->id,
            'smm_director_run_id' => $director->id,
            'generation_run_id' => $generation->id,
            'status' => 'active',
            'timezone' => $tenant->timezone,
            'starts_on' => now()->toDateString(),
            'ends_on' => now()->addDays(7)->toDateString(),
            'recommended_posts_per_week' => 3,
            'planned_items' => 1,
            'confidence' => 'medium',
            'rationale' => 'Story publish test.',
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
            'rationale' => 'Story publish slot.',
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
            'path' => 'tests/story-publisher/story.'.$extension,
            'mime_type' => $mimeType,
            'width' => 1080,
            'height' => 1920,
            'bytes' => 2048,
            'model' => 'test-model',
            'prompt_hash' => hash('sha256', 'story-publisher'),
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

        return SocialPublication::query()->create([
            'tenant_id' => $tenant->id,
            'calendar_item_id' => $item->id,
            'social_connection_id' => $connection->id,
            'locked_draft_id' => $draft->id,
            'locked_visual_asset_id' => $visual->id,
            'idempotency_key' => (string) Str::uuid(),
            'status' => 'pending',
            'scheduled_for' => $item->planned_for,
        ]);
    }
}
