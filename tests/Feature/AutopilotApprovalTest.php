<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\SmmDirectorRun;
use App\Models\SocialContentCalendarItem;
use App\Models\SocialContentCalendarPlan;
use App\Models\SocialContentDraft;
use App\Models\SocialContentGenerationRun;
use App\Models\SocialVisualAsset;
use App\Models\SocialVisualGenerationRun;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Services\Social\ManageContentApproval;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

final class AutopilotApprovalTest extends TestCase
{
    use RefreshDatabase;

    public function test_system_auto_approval_locks_exact_versions_and_writes_system_audit(): void
    {
        $fixture = $this->fixture('alpha');

        $item = app(ManageContentApproval::class)->approveAutomatically(
            $fixture['tenant'],
            $fixture['item'],
            $fixture['draft']->id,
            $fixture['visual']->id,
            'Autopilot feature test.',
        );

        $this->assertSame('approved', $item->approval_status);
        $this->assertSame($fixture['draft']->id, $item->locked_draft_id);
        $this->assertSame($fixture['visual']->id, $item->locked_visual_asset_id);
        $this->assertNull($item->approved_by_user_id);
        $this->assertNotNull($item->approved_at);
        $this->assertNotNull($item->ready_to_publish_at);
        $this->assertTrue($item->isReadyToPublish());

        $event = $item->approvalEvents()->latest('id')->firstOrFail();

        $this->assertSame('auto_approved', $event->action);
        $this->assertSame('approved', $event->to_status);
        $this->assertNull($event->user_id);
        $this->assertSame($fixture['draft']->id, $event->locked_draft_id);
        $this->assertSame($fixture['visual']->id, $event->locked_visual_asset_id);
        $this->assertFalse((bool) ($event->snapshot['human_approval'] ?? true));
        $this->assertTrue((bool) ($event->snapshot['autopilot'] ?? false));
        $this->assertSame(
            'auto_publish',
            $event->snapshot['approval_mode'] ?? null,
        );
    }

    public function test_system_auto_approval_rejects_visual_from_another_tenant(): void
    {
        $alpha = $this->fixture('alpha');
        $beta = $this->fixture('beta');

        try {
            app(ManageContentApproval::class)->approveAutomatically(
                $alpha['tenant'],
                $alpha['item'],
                $alpha['draft']->id,
                $beta['visual']->id,
            );

            $this->fail('Expected cross-tenant visual approval to be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'No approved visual exists for this exact calendar draft.',
                $exception->getMessage(),
            );
        }

        $fresh = SocialContentCalendarItem::query()
            ->findOrFail($alpha['item']->id);

        $this->assertSame('pending', $fresh->approval_status);
        $this->assertNull($fresh->locked_draft_id);
        $this->assertNull($fresh->locked_visual_asset_id);
        $this->assertNull($fresh->approved_at);
        $this->assertNull($fresh->ready_to_publish_at);
        $this->assertSame(0, $fresh->approvalEvents()->count());
    }

    public function test_complete_carousel_bundle_can_be_auto_approved(): void
    {
        $fixture = $this->carouselFixture('carousel-complete');

        $item = app(ManageContentApproval::class)->approveAutomatically(
            $fixture['tenant'],
            $fixture['item'],
            $fixture['draft']->id,
            $fixture['cover']->id,
        );

        $this->assertSame('approved', $item->approval_status);
        $this->assertSame($fixture['cover']->id, $item->locked_visual_asset_id);

        $event = $item->approvalEvents()->latest('id')->firstOrFail();

        $this->assertSame('auto_approved', $event->action);
        $this->assertSame(
            $fixture['assets']->pluck('id')->map('intval')->values()->all(),
            $event->snapshot['visual_bundle']['asset_ids'] ?? [],
        );
        $this->assertSame(
            $fixture['set_uuid'],
            $event->snapshot['visual_bundle']['carousel_set_uuid'] ?? null,
        );
    }

    public function test_incomplete_carousel_bundle_cannot_be_auto_approved(): void
    {
        $fixture = $this->carouselFixture('carousel-incomplete');

        $fixture['assets']->last()->forceFill([
            'status' => 'rejected',
            'approved_at' => null,
        ])->save();

        try {
            app(ManageContentApproval::class)->approveAutomatically(
                $fixture['tenant'],
                $fixture['item'],
                $fixture['draft']->id,
                $fixture['cover']->id,
            );

            $this->fail(
                'Expected incomplete carousel approval to be rejected.',
            );
        } catch (RuntimeException $exception) {
            $this->assertSame(
                'Carousel approval requires all four slides to be approved.',
                $exception->getMessage(),
            );
        }

        $fresh = SocialContentCalendarItem::query()
            ->findOrFail($fixture['item']->id);

        $this->assertSame('pending', $fresh->approval_status);
        $this->assertNull($fresh->locked_visual_asset_id);
        $this->assertNull($fresh->ready_to_publish_at);
        $this->assertSame(0, $fresh->approvalEvents()->count());
    }

    /**
     * @return array{
     *   tenant:Tenant,
     *   draft:SocialContentDraft,
     *   item:SocialContentCalendarItem,
     *   cover:SocialVisualAsset,
     *   assets:\Illuminate\Support\Collection<int,SocialVisualAsset>,
     *   set_uuid:string
     * }
     */
    private function carouselFixture(string $slug): array
    {
        $fixture = $this->fixture($slug);

        $fixture['draft']->forceFill([
            'content_type' => 'carousel',
        ])->save();

        $visualRunId = $fixture['visual']->visual_generation_run_id;
        $fixture['visual']->delete();

        $setUuid = (string) Str::uuid();
        $assets = collect();

        for ($index = 1; $index <= 4; $index++) {
            $assets->push(SocialVisualAsset::query()->create([
                'tenant_id' => $fixture['tenant']->id,
                'visual_generation_run_id' => $visualRunId,
                'calendar_item_id' => $fixture['item']->id,
                'social_content_draft_id' => $fixture['draft']->id,
                'asset_group_uuid' => (string) Str::uuid(),
                'version' => 1,
                'status' => 'approved',
                'asset_type' => 'image',
                'purpose' => $index === 1
                    ? 'carousel_cover'
                    : 'carousel_slide',
                'disk' => 'local',
                'path' => 'tests/'.$slug.'/slide-'.$index.'.jpg',
                'mime_type' => 'image/jpeg',
                'width' => 1024,
                'height' => 1280,
                'bytes' => 2048,
                'model' => 'test-model',
                'prompt_hash' => hash('sha256', $slug.'-'.$index),
                'metadata' => [
                    'carousel_set_uuid' => $setUuid,
                    'slide_index' => $index,
                    'slide_count' => 4,
                ],
                'generated_at' => now(),
                'approved_at' => now(),
            ]));
        }

        $assetIds = $assets
            ->pluck('id')
            ->map('intval')
            ->values()
            ->all();

        foreach ($assets as $asset) {
            $asset->forceFill([
                'metadata' => [
                    ...($asset->metadata ?? []),
                    'carousel_asset_ids' => $assetIds,
                ],
            ])->save();
        }

        return [
            'tenant' => $fixture['tenant'],
            'draft' => $fixture['draft']->refresh(),
            'item' => $fixture['item']->refresh(),
            'cover' => $assets->first()->refresh(),
            'assets' => $assets->map->refresh(),
            'set_uuid' => $setUuid,
        ];
    }

    /**
     * @return array{
     *   tenant:Tenant,
     *   draft:SocialContentDraft,
     *   item:SocialContentCalendarItem,
     *   visual:SocialVisualAsset
     * }
     */
    private function fixture(string $slug): array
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
            'target_audience' => 'prospective customers',
            'content_pillar' => 'education',
            'angle' => 'useful idea',
            'hook' => 'A useful idea',
            'headline' => 'Useful content',
            'caption' => 'Useful verified content.',
            'cta' => 'Learn more',
            'hashtags' => ['#example'],
            'visual_brief' => 'Clean editorial image.',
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
            'path' => 'tests/'.$slug.'/image.jpg',
            'mime_type' => 'image/jpeg',
            'width' => 1024,
            'height' => 1280,
            'bytes' => 2048,
            'model' => 'test-model',
            'prompt_hash' => hash('sha256', $slug),
            'metadata' => [],
            'generated_at' => now(),
            'approved_at' => now(),
        ]);

        return compact('tenant', 'draft', 'item', 'visual');
    }
}
