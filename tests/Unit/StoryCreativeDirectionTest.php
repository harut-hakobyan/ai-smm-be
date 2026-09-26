<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Models\SocialContentDraft;
use App\Models\Tenant;
use App\Services\Social\ChooseStoryCreativeDirection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

final class StoryCreativeDirectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_floral_story_gets_complete_creative_direction(): void
    {
        $direction = app(ChooseStoryCreativeDirection::class)->choose(
            $this->tenant(1),
            $this->draft(900, 'consideration'),
            [
                'industry' => 'Flower shop',
                'description' => 'Premium bouquets and flower delivery.',
            ],
            [
                'domain_summary' => 'A wrapped bouquet of pink and white flowers.',
            ],
        );

        $this->assertSame(
            'floral_brand_system',
            $direction['brand_system'],
        );

        foreach ([
            'style_family',
            'composition_family',
            'palette_family',
            'lighting_family',
            'layout_family',
            'art_direction',
        ] as $key) {
            $this->assertIsString($direction[$key] ?? null);
            $this->assertNotSame('', trim((string) $direction[$key]));
        }
    }

    public function test_recent_repeated_signature_style_is_penalized(): void
    {
        Schema::disableForeignKeyConstraints();

        try {
            foreach ([1, 2, 3] as $index) {
                DB::table('social_visual_assets')->insert([
                    'tenant_id' => 1,
                    'visual_generation_run_id' => 100 + $index,
                    'calendar_item_id' => 200 + $index,
                    'social_content_draft_id' => 300 + $index,
                    'asset_group_uuid' => (string) Str::uuid(),
                    'supersedes_asset_id' => null,
                    'version' => 1,
                    'status' => 'approved',
                    'asset_type' => 'image',
                    'purpose' => 'story_image',
                    'disk' => 'local',
                    'path' => 'test/story-'.$index.'.jpg',
                    'mime_type' => 'image/jpeg',
                    'width' => 1024,
                    'height' => 1824,
                    'bytes' => 2000,
                    'model' => 'test-model',
                    'prompt_hash' => hash('sha256', 'story-'.$index),
                    'metadata' => json_encode([
                        'story_style_preset' => 'premium_floral_signature',
                        'creative_direction' => [
                            'brand_system' => 'floral_brand_system',
                            'style_family' => 'romantic_pastel',
                            'composition_family' => 'centered_product',
                            'palette_family' => 'blush_cream_soft_pink',
                            'lighting_family' => 'soft_window_light',
                            'layout_family' => 'headline_top_cta_bottom',
                            'art_direction' => 'Legacy repeated signature.',
                        ],
                    ], JSON_THROW_ON_ERROR),
                    'generated_at' => now(),
                    'approved_at' => now(),
                    'created_at' => now()->subMinutes($index),
                    'updated_at' => now(),
                ]);
            }
        } finally {
            Schema::enableForeignKeyConstraints();
        }

        $direction = app(ChooseStoryCreativeDirection::class)->choose(
            $this->tenant(1),
            $this->draft(999, 'consideration'),
            [
                'industry' => 'Flower shop',
                'description' => 'Premium bouquets and flower delivery.',
            ],
        );

        $this->assertNotSame(
            'romantic_pastel',
            $direction['style_family'],
        );
        $this->assertNotSame(
            'headline_top_cta_bottom',
            $direction['layout_family'],
        );
        $this->assertContains(
            'romantic_pastel',
            $direction['recently_avoided'],
        );
    }

    private function tenant(int $id): Tenant
    {
        $tenant = new Tenant();
        $tenant->setAttribute('id', $id);

        return $tenant;
    }

    private function draft(
        int $id,
        string $funnelStage,
    ): SocialContentDraft {
        $draft = new SocialContentDraft();
        $draft->setAttribute('id', $id);
        $draft->forceFill([
            'content_type' => 'story',
            'funnel_stage' => $funnelStage,
            'content_pillar' => 'gift ideas',
            'angle' => 'A thoughtful bouquet gift',
            'hook' => 'A beautiful gift for a special moment',
            'headline' => 'A special gift',
            'caption' => 'Choose a bouquet for someone special.',
            'visual_brief' => 'Premium flower Story with a real bouquet as hero.',
        ]);

        return $draft;
    }
}
