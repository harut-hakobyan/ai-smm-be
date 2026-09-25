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
use App\Services\Social\ValidateTenantPublishableVisual;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

final class CarouselPublishableVisualTest extends TestCase
{
    use RefreshDatabase;

    public function test_valid_carousel_requires_exact_four_slide_manifest(): void
    {
        $fixture = $this->fixture('alpha');

        $bundle = app(ValidateTenantPublishableVisual::class)->validate(
            $fixture['tenant'],
            $fixture['item'],
            $fixture['draft'],
            $fixture['slides'][0],
        );

        $this->assertSame('carousel', $bundle['content_type']);
        $this->assertSame($fixture['slides'][0]->id, $bundle['representative_asset_id']);
        $this->assertSame(
            array_map(static fn (SocialVisualAsset $asset): int => $asset->id, $fixture['slides']),
            $bundle['asset_ids'],
        );
        $this->assertSame($fixture['set_uuid'], $bundle['carousel_set_uuid']);
    }

    public function test_carousel_is_rejected_when_any_slide_is_not_approved(): void
    {
        $fixture = $this->fixture('alpha');

        $fixture['slides'][2]->forceFill([
            'status' => 'needs_revision',
            'approved_at' => null,
        ])->save();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            'Carousel approval requires all four slides to be approved.',
        );

        app(ValidateTenantPublishableVisual::class)->validate(
            $fixture['tenant'],
            $fixture['item'],
            $fixture['draft'],
            $fixture['slides'][0],
        );
    }

    public function test_carousel_manifest_cannot_include_another_tenants_slide(): void
    {
        $alpha = $this->fixture('alpha');
        $beta = $this->fixture('beta');

        $manifest = [
            $alpha['slides'][0]->id,
            $alpha['slides'][1]->id,
            $alpha['slides'][2]->id,
            $beta['slides'][3]->id,
        ];

        $cover = $alpha['slides'][0];
        $metadata = is_array($cover->metadata) ? $cover->metadata : [];
        $cover->forceFill([
            'metadata' => [
                ...$metadata,
                'carousel_asset_ids' => $manifest,
            ],
        ])->save();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            'Carousel approval requires all four slides to be approved.',
        );

        app(ValidateTenantPublishableVisual::class)->validate(
            $alpha['tenant'],
            $alpha['item'],
            $alpha['draft'],
            $cover->fresh(),
        );
    }

    /**
     * @return array{
     *   tenant:Tenant,
     *   draft:SocialContentDraft,
     *   item:SocialContentCalendarItem,
     *   slides:list<SocialVisualAsset>,
     *   set_uuid:string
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
            'content_type' => 'carousel',
            'funnel_stage' => 'discovery',
            'target_audience' => 'prospective customers',
            'content_pillar' => 'education',
            'angle' => 'useful sequence',
            'hook' => 'Four useful ideas',
            'headline' => 'Useful carousel',
            'caption' => 'Useful verified carousel content.',
            'cta' => 'Learn more',
            'hashtags' => ['#example'],
            'visual_brief' => 'Four coherent editorial images.',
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
            'rationale' => 'Carousel test calendar.',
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
            'rationale' => 'Carousel test slot.',
            'evidence' => [],
        ]);

        $visualRun = SocialVisualGenerationRun::query()->create([
            'tenant_id' => $tenant->id,
            'calendar_plan_id' => $plan->id,
            'status' => 'completed',
            'request' => ['trigger' => 'test'],
            'result' => ['approved' => 4],
            'completed_at' => now(),
        ]);

        $setUuid = (string) Str::uuid();
        $slides = [];

        for ($index = 1; $index <= 4; $index++) {
            $slides[] = SocialVisualAsset::query()->create([
                'tenant_id' => $tenant->id,
                'visual_generation_run_id' => $visualRun->id,
                'calendar_item_id' => $item->id,
                'social_content_draft_id' => $draft->id,
                'asset_group_uuid' => (string) Str::uuid(),
                'version' => 1,
                'status' => 'approved',
                'asset_type' => 'image',
                'purpose' => $index === 1
                    ? 'carousel_cover'
                    : 'carousel_slide',
                'disk' => 'local',
                'path' => 'tests/'.$slug.'/carousel-'.$index.'.jpg',
                'mime_type' => 'image/jpeg',
                'width' => 1024,
                'height' => 1280,
                'bytes' => 2048,
                'model' => 'test-model',
                'prompt_hash' => hash('sha256', $slug.'-'.$index),
                'metadata' => [
                    'content_type' => 'carousel',
                    'carousel_set_uuid' => $setUuid,
                    'slide_index' => $index,
                    'slide_count' => 4,
                    'slide_role' => $index === 1 ? 'cover' : 'context',
                ],
                'generated_at' => now(),
                'approved_at' => now(),
            ]);
        }

        $assetIds = array_map(
            static fn (SocialVisualAsset $asset): int => $asset->id,
            $slides,
        );

        foreach ($slides as $slide) {
            $metadata = is_array($slide->metadata) ? $slide->metadata : [];

            $slide->forceFill([
                'metadata' => [
                    ...$metadata,
                    'carousel_asset_ids' => $assetIds,
                ],
            ])->save();
        }

        $slides = array_map(
            static fn (SocialVisualAsset $asset): SocialVisualAsset => $asset->fresh(),
            $slides,
        );

        return [
            'tenant' => $tenant,
            'draft' => $draft,
            'item' => $item,
            'slides' => $slides,
            'set_uuid' => $setUuid,
        ];
    }
}
