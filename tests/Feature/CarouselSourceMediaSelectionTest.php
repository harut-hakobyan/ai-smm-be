<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\SmmDirectorRun;
use App\Models\SocialContentCalendarItem;
use App\Models\SocialContentCalendarPlan;
use App\Models\SocialContentDraft;
use App\Models\SocialContentGenerationRun;
use App\Models\SocialSourceAsset;
use App\Models\Tenant;
use App\Services\Social\SelectTenantCarouselSourceImages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

final class CarouselSourceMediaSelectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_carousel_prefers_relevant_media_library_images_and_reuses_them_when_needed(): void
    {
        [$tenant, $item] = $this->fixture();

        $roses = $this->source(
            $tenant,
            'Rose bouquet',
            ['flowers', 'roses', 'bouquet'],
            'Premium pink rose bouquet with wrapped florist presentation.',
        );
        $tulips = $this->source(
            $tenant,
            'Tulip bouquet',
            ['flowers', 'tulips', 'bouquet'],
            'Fresh tulip bouquet prepared as an elegant flower gift.',
        );
        $carPart = $this->source(
            $tenant,
            'Engine part',
            ['engine', 'car', 'part'],
            'Automotive engine component on a workshop table.',
        );

        $plan = [
            'theme' => 'Flower gift inspiration',
            'continuity' => 'Premium florist carousel',
            'slides' => [
                [
                    'slide_index' => 1,
                    'role' => 'cover',
                    'visual_direction' => 'Hero flower bouquet with roses',
                    'composition' => 'Editorial bouquet cover',
                    'alt_text' => 'Rose bouquet gift',
                ],
                [
                    'slide_index' => 2,
                    'role' => 'detail',
                    'visual_direction' => 'Close flower and wrapping detail',
                    'composition' => 'Macro floral detail',
                    'alt_text' => 'Bouquet flower detail',
                ],
                [
                    'slide_index' => 3,
                    'role' => 'variation',
                    'visual_direction' => 'Fresh tulip bouquet option',
                    'composition' => 'Lifestyle flower scene',
                    'alt_text' => 'Tulip bouquet',
                ],
                [
                    'slide_index' => 4,
                    'role' => 'closing',
                    'visual_direction' => 'Premium flower gift closing image',
                    'composition' => 'Clean florist product frame',
                    'alt_text' => 'Flower gift bouquet',
                ],
            ],
        ];

        $selected = app(SelectTenantCarouselSourceImages::class)
            ->select($tenant, $item, $plan);

        $this->assertCount(4, $selected);

        $selectedIds = collect($selected)
            ->map(static fn (array $row): int => (int) $row['asset']->id)
            ->values();

        $this->assertTrue($selectedIds->contains($roses->id));
        $this->assertTrue($selectedIds->contains($tulips->id));
        $this->assertFalse($selectedIds->contains($carPart->id));
        $this->assertCount(2, $selectedIds->unique());
        $this->assertSame(
            2,
            collect($selected)->where('mode', 'direct')->count(),
        );
        $this->assertSame(
            2,
            collect($selected)->where('mode', 'ai_transform')->count(),
        );
    }

    public function test_carousel_without_ai_uses_only_unique_real_images(): void
    {
        [$tenant, $item] = $this->fixture();

        $this->source(
            $tenant,
            'Rose bouquet',
            ['flowers', 'roses', 'bouquet'],
            'Premium pink rose bouquet with wrapped florist presentation.',
        );
        $this->source(
            $tenant,
            'Tulip bouquet',
            ['flowers', 'tulips', 'bouquet'],
            'Fresh tulip bouquet prepared as an elegant flower gift.',
        );

        $selected = app(SelectTenantCarouselSourceImages::class)
            ->select($tenant, $item, [
                'slides' => [
                    [
                        'slide_index' => 1,
                        'role' => 'cover',
                        'visual_direction' => 'Hero flower bouquet',
                    ],
                    [
                        'slide_index' => 2,
                        'role' => 'detail',
                        'visual_direction' => 'Flower wrapping detail',
                    ],
                    [
                        'slide_index' => 3,
                        'role' => 'variation',
                        'visual_direction' => 'Fresh bouquet option',
                    ],
                    [
                        'slide_index' => 4,
                        'role' => 'closing',
                        'visual_direction' => 'Flower gift closing image',
                    ],
                ],
            ], false);

        $this->assertCount(2, $selected);
        $this->assertCount(
            2,
            collect($selected)
                ->pluck('asset.id')
                ->unique(),
        );
        $this->assertTrue(
            collect($selected)->every(
                static fn (array $row): bool =>
                    ($row['mode'] ?? null) === 'direct'
                    && ($row['reused'] ?? true) === false,
            ),
        );
    }

    public function test_carousel_returns_no_source_when_media_library_has_no_relevant_match(): void
    {
        [$tenant, $item] = $this->fixture();

        $this->source(
            $tenant,
            'Engine part',
            ['engine', 'car', 'part'],
            'Automotive engine component on a workshop table.',
        );

        $selected = app(SelectTenantCarouselSourceImages::class)
            ->select($tenant, $item, [
                'slides' => [
                    [
                        'slide_index' => 1,
                        'role' => 'cover',
                        'visual_direction' => 'Rose bouquet hero',
                        'composition' => 'Floral editorial',
                        'alt_text' => 'Flower bouquet',
                    ],
                ],
            ]);

        $this->assertSame([], $selected);
    }

    /** @return array{0:Tenant,1:SocialContentCalendarItem} */
    private function fixture(): array
    {
        $tenant = Tenant::query()->create([
            'name' => 'Muse Flower',
            'slug' => 'muse-'.Str::lower(Str::random(8)),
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
            'funnel_stage' => 'consideration',
            'target_audience' => 'People choosing a flower gift',
            'content_pillar' => 'flowers and bouquets',
            'angle' => 'Rose and tulip bouquet inspiration',
            'hook' => 'Choose a flower bouquet for a thoughtful gift',
            'headline' => 'Flower gift inspiration',
            'caption' => 'Explore rose and tulip bouquet ideas.',
            'cta' => 'Send us a message',
            'hashtags' => ['#flowers'],
            'visual_brief' => 'Premium florist carousel featuring real bouquet flowers and wrapping.',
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
            'rationale' => 'Carousel source-media test.',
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
            'slot_confidence' => 'medium',
            'rationale' => 'Carousel source-media test slot.',
            'evidence' => [],
        ]);

        return [$tenant, $item];
    }

    /**
     * @param list<string> $tags
     */
    private function source(
        Tenant $tenant,
        string $title,
        array $tags,
        string $summary,
    ): SocialSourceAsset {
        return SocialSourceAsset::query()->create([
            'tenant_id' => $tenant->id,
            'status' => 'active',
            'ai_enabled' => true,
            'asset_type' => 'image',
            'source_type' => 'upload',
            'disk' => 'local',
            'path' => 'tests/'.Str::uuid().'.jpg',
            'original_name' => Str::slug($title).'.jpg',
            'mime_type' => 'image/jpeg',
            'bytes' => 2048,
            'width' => 1080,
            'height' => 1350,
            'orientation' => 'vertical',
            'title' => $title,
            'alt_text' => $summary,
            'tags' => $tags,
            'metadata' => [
                'image_profile' => [
                    'profile_version' => 2,
                    'confidence' => 'high',
                    'summary' => $summary,
                    'domain_summary' => $summary,
                    'business_entities' => [],
                    'business_attributes' => [],
                    'content_opportunities' => $tags,
                    'tags' => $tags,
                ],
            ],
            'usage_count' => 0,
        ]);
    }
}
