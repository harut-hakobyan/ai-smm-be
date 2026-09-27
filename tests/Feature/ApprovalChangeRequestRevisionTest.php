<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\ProcessApprovalChangeRequestJob;
use App\Models\SmmDirectorRun;
use App\Models\SocialContentCalendarItem;
use App\Models\SocialContentCalendarPlan;
use App\Models\SocialContentDraft;
use App\Models\SocialContentGenerationRun;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use Tests\TestCase;

final class ApprovalChangeRequestRevisionTest extends TestCase
{
    use RefreshDatabase;

    public function test_request_changes_queues_ai_revision_and_exposes_progress(): void
    {
        Bus::fake();

        [$user, $tenant, $item] = $this->fixture();

        $response = $this->actingAs($user)
            ->postJson(
                '/api/v1/tenants/'.$tenant->slug.
                '/approval-queue/'.$item->id.'/request-changes',
                ['comment' => 'Make the caption shorter and strengthen the CTA.'],
            )
            ->assertOk()
            ->assertJsonPath('data.approval_status', 'changes_requested')
            ->assertJsonPath('data.revision.status', 'queued');

        $eventId = (int) $response->json('data.history.0.id');

        $this->assertDatabaseHas('social_content_approval_events', [
            'id' => $eventId,
            'tenant_id' => $tenant->id,
            'calendar_item_id' => $item->id,
            'action' => 'changes_requested',
            'to_status' => 'changes_requested',
        ]);

        $event = $item->approvalEvents()->findOrFail($eventId);

        $this->assertSame(
            'queued',
            $event->snapshot['revision']['status'] ?? null,
        );
        $this->assertNull($item->refresh()->ready_to_publish_at);
        $this->assertSame(
            'changes_requested',
            $item->refresh()->approval_status,
        );

        Bus::assertDispatched(
            ProcessApprovalChangeRequestJob::class,
            static fn (ProcessApprovalChangeRequestJob $job): bool =>
                $job->tenantId === $tenant->id
                && $job->calendarItemId === $item->id
                && $job->approvalEventId === $eventId,
        );
    }

    /** @return array{0:User,1:Tenant,2:SocialContentCalendarItem} */
    private function fixture(): array
    {
        $user = User::query()->create([
            'name' => 'Approval Owner',
            'email' => 'approval-revision-'.uniqid().'@example.com',
            'password' => 'password-1234',
        ]);

        $tenant = Tenant::query()->create([
            'name' => 'Approval Revision',
            'slug' => 'approval-revision-'.uniqid(),
            'status' => 'active',
            'timezone' => 'Asia/Yerevan',
        ]);

        $tenant->users()->attach($user->id, ['role' => 'owner']);

        TenantSetting::query()->create([
            'tenant_id' => $tenant->id,
            'autopilot_enabled' => true,
            'publishing_enabled' => true,
            'approval_mode' => 'approval_required',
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
            'content_type' => 'photo',
            'funnel_stage' => 'discovery',
            'target_audience' => 'customers',
            'content_pillar' => 'education',
            'angle' => 'useful idea',
            'hook' => 'Useful idea',
            'headline' => 'Useful content',
            'caption' => 'A useful caption that can be improved.',
            'cta' => 'Learn more',
            'hashtags' => ['#example'],
            'visual_brief' => 'Use a clean real tenant-owned product photo.',
            'source_snapshot' => ['business_facts' => []],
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
            'rationale' => 'Test calendar.',
            'evidence' => [],
            'planning_snapshot' => [],
            'planned_at' => now(),
        ]);

        $item = SocialContentCalendarItem::query()->create([
            'tenant_id' => $tenant->id,
            'calendar_plan_id' => $plan->id,
            'social_content_draft_id' => $draft->id,
            'sequence' => 1,
            'planned_for' => now()->addDay(),
            'status' => 'suggested',
            'approval_status' => 'pending',
            'slot_source' => 'baseline',
            'slot_confidence' => 'low',
            'rationale' => 'Test slot.',
            'evidence' => [],
        ]);

        return [$user, $tenant, $item];
    }
}
