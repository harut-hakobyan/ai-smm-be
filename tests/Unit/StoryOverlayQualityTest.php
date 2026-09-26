<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Social\AnalyzeStoryOverlayPlacement;
use App\Services\Social\BuildStoryOverlayPlan;
use App\Services\Social\GenerateTenantVisualAsset;
use App\Services\Social\RenderStoryOverlayAsset;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

final class StoryOverlayQualityTest extends TestCase
{
    public function test_detects_premium_floral_signature_from_tenant_context(): void
    {
        $creator = (new ReflectionClass(GenerateTenantVisualAsset::class))
            ->newInstanceWithoutConstructor();

        $method = new ReflectionMethod(GenerateTenantVisualAsset::class, 'storyStylePreset');
        $method->setAccessible(true);

        $this->assertSame(
            'premium_floral_signature',
            $method->invoke(
                $creator,
                ['description' => 'Premium flower shop and bouquet delivery'],
                ['objects' => ['pink roses', 'bouquet']],
            ),
        );

        $this->assertSame(
            'premium_editorial_signature',
            $method->invoke(
                $creator,
                ['description' => 'Private tour operator'],
                ['objects' => ['mountain', 'car']],
            ),
        );
    }

    public function test_signature_svg_uses_negative_space_layout_and_rounded_cta(): void
    {
        $renderer = (new ReflectionClass(RenderStoryOverlayAsset::class))
            ->newInstanceWithoutConstructor();

        $method = new ReflectionMethod(RenderStoryOverlayAsset::class, 'buildSvg');
        $method->setAccessible(true);

        $svg = $method->invoke(
            $renderer,
            [
                'template' => 'headline_cta',
                'eyebrow' => '',
                'headline' => 'A bouquet that speaks for you',
                'subheadline' => 'Elegant flowers for meaningful moments',
                'cta' => 'Message us for details',
                'handle' => '@muse_flower_shop',
                'poll_question' => '',
                'poll_options' => [],
            ],
            [
                'style_preset' => 'premium_floral_signature',
                'headline_anchor' => 'top_left',
                'headline_scale' => 'compact',
                'text_tone' => 'dark',
                'support_position' => 'under_headline',
                'cta_anchor' => 'bottom_center',
            ],
            'en',
        );

        $this->assertStringContainsString('width="1024"', $svg);
        $this->assertStringContainsString('height="1824"', $svg);
        $this->assertStringContainsString('rx="64"', $svg);
        $this->assertStringContainsString('#F2D4CD', $svg);
        $this->assertStringContainsString('font-family="DejaVu Serif"', $svg);
        $this->assertStringContainsString('@muse_flower_shop', $svg);
        $this->assertStringNotContainsString('fill="#808080"', $svg);
    }

    public function test_placement_fallback_prefers_top_left_for_floral_signature(): void
    {
        $analyzer = (new ReflectionClass(AnalyzeStoryOverlayPlacement::class))
            ->newInstanceWithoutConstructor();

        $method = new ReflectionMethod(AnalyzeStoryOverlayPlacement::class, 'fallback');
        $method->setAccessible(true);

        $asset = new \App\Models\SocialVisualAsset([
            'metadata' => [
                'story_style_preset' => 'premium_floral_signature',
            ],
        ]);

        $placement = $method->invoke($analyzer, $asset);

        $this->assertSame('premium_floral_signature', $placement['style_preset']);
        $this->assertSame('top_left', $placement['headline_anchor']);
        $this->assertSame('dark', $placement['text_tone']);
        $this->assertSame('bottom_center', $placement['cta_anchor']);
    }

    public function test_detects_dangling_english_overlay_copy(): void
    {
        $planner = (new ReflectionClass(BuildStoryOverlayPlan::class))
            ->newInstanceWithoutConstructor();

        $method = new ReflectionMethod(BuildStoryOverlayPlan::class, 'looksIncomplete');
        $method->setAccessible(true);

        $this->assertTrue($method->invoke(
            $planner,
            'Reply with the occasion and preferred colors—we’ll',
            'en',
        ));
        $this->assertTrue($method->invoke(
            $planner,
            'Reply with the occasion and colors—',
            'en',
        ));
        $this->assertFalse($method->invoke(
            $planner,
            'Reply with the occasion & colors',
            'en',
        ));
    }

    public function test_uses_safe_cta_instead_of_truncating_long_copy(): void
    {
        $planner = (new ReflectionClass(BuildStoryOverlayPlan::class))
            ->newInstanceWithoutConstructor();

        $method = new ReflectionMethod(BuildStoryOverlayPlan::class, 'ctaOrFallback');
        $method->setAccessible(true);

        $cta = $method->invoke(
            $planner,
            'Reply with the occasion and preferred colors—we’ll help you choose the perfect bouquet',
            '',
            'en',
        );

        $this->assertSame('Message us for details', $cta);
        $this->assertLessThanOrEqual(38, mb_strlen($cta));
    }

    public function test_renderer_fits_complete_copy_without_dropping_words(): void
    {
        $renderer = (new ReflectionClass(RenderStoryOverlayAsset::class))
            ->newInstanceWithoutConstructor();

        $method = new ReflectionMethod(RenderStoryOverlayAsset::class, 'fitText');
        $method->setAccessible(true);

        $original = 'Reply with the occasion and preferred colors';
        $result = $method->invoke(
            $renderer,
            $original,
            36,
            2,
            29,
            23,
        );

        $this->assertIsArray($result);
        $this->assertSame(
            $original,
            preg_replace('/\s+/u', ' ', str_replace("\n", ' ', $result['text'])),
        );
        $this->assertGreaterThanOrEqual(23, $result['font_size']);
        $this->assertLessThanOrEqual(29, $result['font_size']);
    }

    public function test_renderer_refuses_impossible_copy_instead_of_clipping(): void
    {
        $renderer = (new ReflectionClass(RenderStoryOverlayAsset::class))
            ->newInstanceWithoutConstructor();

        $method = new ReflectionMethod(RenderStoryOverlayAsset::class, 'fitText');
        $method->setAccessible(true);

        $this->expectException(RuntimeException::class);

        $method->invoke(
            $renderer,
            str_repeat('extraordinarywordwithoutspaces', 8),
            10,
            1,
            30,
            28,
        );
    }
}
