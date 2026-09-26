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
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

final class SafeWorkflowCleanupTest extends TestCase
{
    use RefreshDatabase;

    public function test_calendar_cleanup_hides_item_and_makes_it_non_publishable(): void
    {
        $fixture = $this->workflowFixture('calendar');

        $this->actingAs($fixture['user'])
            ->deleteJson(
                '/api/v1/tenants/'.$fixture['tenant']->slug.
                '/content-calendar/'.$fixture['item']->id
            )
            ->assertOk()
            ->assertJsonPath('data.mode', 'archived');

        $item = $fixture['item']->fresh();

        $this->assertNotNull($item?->calendar_archived_at);
        $this->assertFalse($item?->isReadyToPublish() ?? true);

        $this->actingAs($fixture['user'])
            ->getJson('/api/v1/tenants/'.$fixture['tenant']->slug.'/content-calendar')
            ->assertOk()
            ->assertJsonCount(0, 'data.active_plan.items');
    }

    public function test_visual_cleanup_preserves_asset_but_resets_unpublished_approval_and_archives_publication(): void
    {
        $fixture = $this->workflowFixture('visual');

        $this->actingAs($fixture['user'])
            ->deleteJson(
                '/api/v1/tenants/'.$fixture['tenant']->slug.
                '/visual-assets/'.$fixture['visual']->asset_group_uuid
            )
            ->assertOk()
            ->assertJsonPath('data.mode', 'archived');

        $visual = $fixture['visual']->fresh();
        $item = $fixture['item']->fresh();
        $publication = $fixture['publication']->fresh();

        $this->assertNotNull($visual?->archived_at);
        $this->assertSame('pending', $item?->approval_status);
        $this->assertNull($item?->locked_draft_id);
        $this->assertNull($item?->locked_visual_asset_id);
        $this->assertNull($item?->ready_to_publish_at);
        $this->assertNotNull($publication?->archived_at);

        $this->assertDatabaseHas('social_visual_assets', [
            'id' => $fixture['visual']->id,
        ]);
        $this->assertDatabaseHas('social_publications', [
            'id' => $fixture['publication']->id,
        ]);
    }

    public function test_approval_cleanup_hides_item_and_blocks_future_publish_without_deleting_history(): void
    {
        $fixture = $this->workflowFixture('approval');

        $this->actingAs($fixture['user'])
            ->deleteJson(
                '/api/v1/tenants/'.$fixture['tenant']->slug.
                '/approval-queue/'.$fixture['item']->id
            )
            ->assertOk()
            ->assertJsonPath('data.mode', 'archived');

        $item = $fixture['item']->fresh();
        $publication = $fixture['publication']->fresh();

        $this->assertNotNull($item?->approval_archived_at);
        $this->assertFalse($item?->isReadyToPublish() ?? true);
        $this->assertNotNull($publication?->archived_at);

        $this->actingAs($fixture['user'])
            ->getJson('/api/v1/tenants/'.$fixture['tenant']->slug.'/approval-queue')
            ->assertOk()
            ->assertJsonCount(0, 'data.items');

        $this->assertDatabaseHas('social_content_calendar_items', [
            'id' => $fixture['item']->id,
        ]);
    }

    public function test_publisher_cleanup_hides_published_record_but_preserves_instagram_and_database_history(): void
    {
        $fixture = $this->workflowFixture('publisher', true);

        $this->actingAs($fixture['user'])
            ->deleteJson(
                '/api/v1/tenants/'.$fixture['tenant']->slug.
                '/publisher/'.$fixture['publication']->id
            )
            ->assertOk()
            ->assertJsonPath('data.mode', 'archived')
            ->assertJsonPath('data.published_record_preserved', true);

        $publication = $fixture['publication']->fresh();
        $item = $fixture['item']->fresh();

        $this->assertSame('published', $publication?->status);
        $this->assertSame('ig-media-publisher', $publication?->instagram_media_id);
        $this->assertNotNull($publication?->archived_at);
        $this->assertNotNull($item?->publisher_archived_at);

        $this->actingAs($fixture['user'])
            ->getJson('/api/v1/tenants/'.$fixture['tenant']->slug.'/publisher')
            ->assertOk()
            ->assertJsonCount(0, 'data.publications');

        $this->assertDatabaseHas('social_publications', [
            'id' => $fixture['publication']->id,
            'status' => 'published',
            'instagram_media_id' => 'ig-media-publisher',
        ]);
    }

    public function test_manual_create_history_cleanup_archives_completed_run_but_rejects_active_run(): void
    {
        [$user, $tenant, $director] = $this->baseFixture('manual');

        $completed = SocialContentGenerationRun::query()->create([
            'tenant_id' => $tenant->id,
            'smm_director_run_id' => $director->id,
            'status' => 'completed',
            'request' => [
                'trigger' => 'manual_create',
                'manual_direction' => [
                    'content_type' => 'photo',
                    'topic' => 'Completed manual test',
                    'language' => 'en',
                ],
            ],
            'result' => ['manual_content' => ['status' => 'completed']],
            'completed_at' => now(),
        ]);

        $active = SocialContentGenerationRun::query()->create([
            'tenant_id' => $tenant->id,
            'smm_director_run_id' => $director->id,
            'status' => 'running',
            'request' => [
                'trigger' => 'manual_create',
                'manual_direction' => [
                    'content_type' => 'photo',
                    'topic' => 'Active manual test',
                    'language' => 'en',
                ],
            ],
            'started_at' => now(),
        ]);

        $this->actingAs($user)
            ->deleteJson(
                '/api/v1/tenants/'.$tenant->slug.'/manual-content/'.$completed->id
            )
            ->assertOk()
            ->assertJsonPath('data.mode', 'archived');

        $this->assertNotNull($completed->fresh()?->manual_archived_at);

        $this->actingAs($user)
            ->deleteJson(
                '/api/v1/tenants/'.$tenant->slug.'/manual-content/'.$active->id
            )
            ->assertStatus(422);

        $this->assertNull($active->fresh()?->manual_archived_at);

        $this->actingAs($user)
            ->getJson('/api/v1/tenants/'.$tenant->slug.'/manual-content')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $active->id);
    }

    /**
     * @return array{
     *   user:User,
     *   tenant:Tenant,
     *   draft:SocialContentDraft,
     *   item:SocialContentCalendarItem,
     *   visual:SocialVisualAsset,
     *   publication:SocialPublication
     * }
     */
    private function workflowFixture(string $slug, bool $published = false): array
    {
        [$user, $tenant, $director] = $this->baseFixture($slug);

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
            'content_type' => 'photo',
            'funnel_stage' => 'consideration',
            'target_audience' => 'test audience',
            'content_pillar' => 'education',
            'angle' => 'safe cleanup',
            'hook' => 'Safe cleanup hook',
            'headline' => 'Safe cleanup '.$slug,
            'caption' => 'Safe cleanup test caption.',
            'cta' => 'Learn more',
            'hashtags' => ['#test'],
            'visual_brief' => 'A safe cleanup test image.',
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
            'rationale' => 'Safe cleanup test.',
            'evidence' => [],
            'planning_snapshot' => [],
            'planned_at' => now(),
        ]);

        $item = SocialContentCalendarItem::query()->create([
            'tenant_id' => $tenant->id,
            'calendar_plan_id' => $plan->id,
            'social_content_draft_id' => $draft->id,
            'sequence' => 1,
            'planned_for' => now()->addMinutes(15),
            'status' => $published ? 'published' : 'scheduled',
            'approval_status' => 'approved',
            'locked_draft_id' => $draft->id,
            'approved_by_user_id' => $user->id,
            'approved_at' => now(),
            'ready_to_publish_at' => now(),
            'slot_source' => 'baseline',
            'slot_confidence' => 'medium',
            'rationale' => 'Safe cleanup slot.',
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
            'asset_type' => 'image',
            'purpose' => 'post_image',
            'disk' => 'local',
            'path' => 'tests/safe-cleanup-'.$slug.'.jpg',
            'mime_type' => 'image/jpeg',
            'width' => 1080,
            'height' => 1350,
            'bytes' => 2048,
            'model' => 'test-model',
            'prompt_hash' => hash('sha256', $slug),
            'metadata' => ['content_type' => 'photo'],
            'generated_at' => now(),
            'approved_at' => now(),
        ]);

        $item->forceFill([
            'locked_visual_asset_id' => $visual->id,
        ])->save();

        config()->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));

        $connection = SocialConnection::query()->create([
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

        $publication = SocialPublication::query()->create([
            'tenant_id' => $tenant->id,
            'calendar_item_id' => $item->id,
            'social_connection_id' => $connection->id,
            'locked_draft_id' => $draft->id,
            'locked_visual_asset_id' => $visual->id,
            'idempotency_key' => (string) Str::uuid(),
            'status' => $published ? 'published' : 'pending',
            'scheduled_for' => $item->planned_for,
            'instagram_media_id' => $published ? 'ig-media-'.$slug : null,
            'permalink' => $published
                ? 'https://www.instagram.com/p/test-'.$slug
                : null,
            'published_at' => $published ? now() : null,
        ]);

        return compact(
            'user',
            'tenant',
            'draft',
            'item',
            'visual',
            'publication',
        );
    }

    /** @return array{0:User,1:Tenant,2:SmmDirectorRun} */
    private function baseFixture(string $slug): array
    {
        $user = User::query()->create([
            'name' => 'Owner',
            'email' => uniqid('safe-'.$slug.'-', true).'@example.com',
            'password' => 'password-1234',
        ]);

        $tenant = Tenant::query()->create([
            'name' => 'Safe Cleanup '.ucfirst($slug),
            'slug' => 'safe-'.$slug.'-'.Str::lower(Str::random(6)),
            'status' => 'active',
            'timezone' => 'Asia/Yerevan',
        ]);

        $tenant->users()->attach($user->id, ['role' => 'owner']);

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

        return [$user, $tenant, $director];
    }
}
