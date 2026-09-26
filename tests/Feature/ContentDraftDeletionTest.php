<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\SmmDirectorRun;
use App\Models\SocialContentCalendarItem;
use App\Models\SocialContentCalendarPlan;
use App\Models\SocialContentDraft;
use App\Models\SocialContentGenerationRun;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

final class ContentDraftDeletionTest extends TestCase
{
    use RefreshDatabase;

    public function test_unused_draft_group_is_deleted_permanently(): void
    {
        [$user, $tenant, $director, $generation] = $this->fixture();
        $group = (string) Str::uuid();

        $draft = $this->draft($tenant, $director, $generation, $group);

        $this->actingAs($user)
            ->deleteJson('/api/v1/tenants/'.$tenant->slug.'/content-drafts/'.$group)
            ->assertOk()
            ->assertJsonPath('data.mode', 'deleted')
            ->assertJsonPath('data.removed_versions', 1);

        $this->assertDatabaseMissing('social_content_drafts', ['id' => $draft->id]);
    }

    public function test_referenced_draft_group_is_archived_without_breaking_calendar_history(): void
    {
        [$user, $tenant, $director, $generation] = $this->fixture();
        $group = (string) Str::uuid();

        $draft = $this->draft($tenant, $director, $generation, $group);
        $item = $this->calendarItem($tenant, $director, $generation, $draft);

        $this->actingAs($user)
            ->deleteJson('/api/v1/tenants/'.$tenant->slug.'/content-drafts/'.$group)
            ->assertOk()
            ->assertJsonPath('data.mode', 'archived');

        $this->assertDatabaseHas('social_content_drafts', ['id' => $draft->id]);
        $this->assertNotNull($draft->fresh()?->archived_at);
        $this->assertDatabaseHas('social_content_calendar_items', ['id' => $item->id]);

        $this->actingAs($user)
            ->getJson('/api/v1/tenants/'.$tenant->slug.'/content-drafts')
            ->assertOk()
            ->assertJsonCount(0, 'data.groups');
    }

    public function test_delete_all_deletes_unused_groups_and_archives_referenced_groups(): void
    {
        [$user, $tenant, $director, $generation] = $this->fixture();

        $unusedGroup = (string) Str::uuid();
        $unused = $this->draft($tenant, $director, $generation, $unusedGroup);

        $usedGroup = (string) Str::uuid();
        $used = $this->draft($tenant, $director, $generation, $usedGroup);
        $this->calendarItem($tenant, $director, $generation, $used);

        $this->actingAs($user)
            ->deleteJson('/api/v1/tenants/'.$tenant->slug.'/content-drafts')
            ->assertOk()
            ->assertJsonPath('data.removed_groups', 2)
            ->assertJsonPath('data.deleted_groups', 1)
            ->assertJsonPath('data.archived_groups', 1);

        $this->assertDatabaseMissing('social_content_drafts', ['id' => $unused->id]);
        $this->assertNotNull($used->fresh()?->archived_at);
    }

    /**
     * @return array{0:User,1:Tenant,2:SmmDirectorRun,3:SocialContentGenerationRun}
     */
    private function fixture(): array
    {
        $user = User::query()->create([
            'name' => 'Owner',
            'email' => uniqid('draft-owner-', true).'@example.com',
            'password' => 'password-1234',
        ]);

        $tenant = Tenant::query()->create([
            'name' => 'Draft Cleanup',
            'slug' => 'draft-cleanup-'.Str::lower(Str::random(8)),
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
                'recommendations' => [
                    ['title' => 'A'],
                    ['title' => 'B'],
                    ['title' => 'C'],
                ],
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

        return [$user, $tenant, $director, $generation];
    }

    private function draft(
        Tenant $tenant,
        SmmDirectorRun $director,
        SocialContentGenerationRun $generation,
        string $group,
    ): SocialContentDraft {
        return SocialContentDraft::query()->create([
            'tenant_id' => $tenant->id,
            'smm_director_run_id' => $director->id,
            'generation_run_id' => $generation->id,
            'draft_group_uuid' => $group,
            'version' => 1,
            'status' => 'approved',
            'language' => 'en',
            'content_type' => 'photo',
            'funnel_stage' => 'consideration',
            'target_audience' => 'test audience',
            'content_pillar' => 'education',
            'angle' => 'test angle',
            'hook' => 'Test hook',
            'headline' => 'Test draft',
            'caption' => 'Test caption',
            'cta' => 'Learn more',
            'hashtags' => ['#test'],
            'visual_brief' => 'Test visual brief',
            'source_snapshot' => [],
            'approved_at' => now(),
        ]);
    }

    private function calendarItem(
        Tenant $tenant,
        SmmDirectorRun $director,
        SocialContentGenerationRun $generation,
        SocialContentDraft $draft,
    ): SocialContentCalendarItem {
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
            'confidence' => 'low',
            'rationale' => 'Draft cleanup test.',
            'evidence' => [],
            'planning_snapshot' => [],
            'planned_at' => now(),
        ]);

        return SocialContentCalendarItem::query()->create([
            'tenant_id' => $tenant->id,
            'calendar_plan_id' => $plan->id,
            'social_content_draft_id' => $draft->id,
            'sequence' => 1,
            'planned_for' => now()->addDay(),
            'status' => 'suggested',
            'approval_status' => 'pending',
            'slot_source' => 'baseline',
            'slot_confidence' => 'low',
            'rationale' => 'Referenced draft.',
            'evidence' => [],
        ]);
    }
}
