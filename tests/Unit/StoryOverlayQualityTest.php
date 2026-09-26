<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Social\BuildStoryOverlayPlan;
use App\Services\Social\RenderStoryOverlayAsset;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

final class StoryOverlayQualityTest extends TestCase
{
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
