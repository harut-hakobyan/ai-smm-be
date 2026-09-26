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

    public function test_signature_spec_uses_premium_floral_cta_geometry(): void
    {
        $renderer = (new ReflectionClass(RenderStoryOverlayAsset::class))
            ->newInstanceWithoutConstructor();

        $method = new ReflectionMethod(RenderStoryOverlayAsset::class, 'signatureSpec');
        $method->setAccessible(true);

        $spec = $method->invoke(
            $renderer,
            [
                'style_preset' => 'premium_floral_signature',
                'headline_anchor' => 'top_left',
                'headline_scale' => 'compact',
                'text_tone' => 'dark',
                'support_position' => 'under_headline',
                'cta_anchor' => 'bottom_center',
            ],
        );

        $this->assertSame('premium_floral_signature', $spec['style']);
        $this->assertSame(64, $spec['cta_radius']);
        $this->assertSame(760, $spec['cta_width']);
        $this->assertSame('#F2D4CD', $spec['cta_fill']);
        $this->assertSame('#B8756C', $spec['cta_circle_fill']);
        $this->assertSame('#5A3E46', $spec['cta_text']);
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
        $this->assertSame(540, $placement['cta_region']['width']);
        $this->assertSame(440, $placement['handle_region']['width']);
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
        $reflection = new ReflectionClass(RenderStoryOverlayAsset::class);
        $renderer = $reflection->newInstanceWithoutConstructor();

        $method = new ReflectionMethod(RenderStoryOverlayAsset::class, 'fitTextByPixels');
        $method->setAccessible(true);
        $font = (string) $reflection->getConstant('SANS');

        $original = 'Reply with the occasion and preferred colors';
        $result = $method->invoke(
            $renderer,
            $original,
            $font,
            540,
            2,
            29,
            17,
        );

        $this->assertIsArray($result);
        $this->assertSame(
            $original,
            preg_replace('/\s+/u', ' ', str_replace("\n", ' ', $result['text'])),
        );
        $this->assertGreaterThanOrEqual(17, $result['font_size']);
        $this->assertLessThanOrEqual(29, $result['font_size']);
    }

    public function test_renderer_fits_armenian_copy_using_real_font_metrics(): void
    {
        $reflection = new ReflectionClass(RenderStoryOverlayAsset::class);
        $renderer = $reflection->newInstanceWithoutConstructor();

        $method = new ReflectionMethod(RenderStoryOverlayAsset::class, 'fitTextByPixels');
        $method->setAccessible(true);
        $font = (string) $reflection->getConstant('SERIF_BOLD');

        $original = 'Փունջ, որը խոսում է քո փոխարեն։';
        $result = $method->invoke(
            $renderer,
            $original,
            $font,
            500,
            3,
            44,
            28,
        );

        $this->assertSame(
            $original,
            preg_replace('/\s+/u', ' ', str_replace("\n", ' ', $result['text'])),
        );
        $this->assertGreaterThanOrEqual(28, $result['font_size']);
    }

    public function test_optional_overlay_copy_hides_instead_of_failing_pipeline(): void
    {
        $reflection = new ReflectionClass(RenderStoryOverlayAsset::class);
        $renderer = $reflection->newInstanceWithoutConstructor();

        $method = new ReflectionMethod(RenderStoryOverlayAsset::class, 'fitOptionalText');
        $method->setAccessible(true);
        $font = (string) $reflection->getConstant('SANS');

        $result = $method->invoke(
            $renderer,
            str_repeat('extraordinarywordwithoutspaces', 8),
            $font,
            80,
            1,
            24,
            18,
        );

        $this->assertSame('', $result['text']);
        $this->assertSame(18, $result['font_size']);
    }

    public function test_renderer_refuses_impossible_required_copy_before_safe_fallback(): void
    {
        $reflection = new ReflectionClass(RenderStoryOverlayAsset::class);
        $renderer = $reflection->newInstanceWithoutConstructor();

        $method = new ReflectionMethod(RenderStoryOverlayAsset::class, 'fitTextByPixels');
        $method->setAccessible(true);
        $font = (string) $reflection->getConstant('SANS');

        $this->expectException(RuntimeException::class);

        $method->invoke(
            $renderer,
            str_repeat('extraordinarywordwithoutspaces', 8),
            $font,
            80,
            1,
            30,
            28,
        );
    }
}
