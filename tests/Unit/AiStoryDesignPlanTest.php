<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Models\SocialVisualAsset;
use App\Services\Social\BuildAiStoryDesignPlan;
use App\Services\Social\RenderStoryOverlayAsset;
use ReflectionClass;
use ReflectionMethod;
use Tests\TestCase;

final class AiStoryDesignPlanTest extends TestCase
{
    public function test_fallback_design_plan_is_safe_and_complete(): void
    {
        $service = (new ReflectionClass(
            BuildAiStoryDesignPlan::class,
        ))->newInstanceWithoutConstructor();

        $method = new ReflectionMethod(
            BuildAiStoryDesignPlan::class,
            'fallback',
        );
        $method->setAccessible(true);

        $asset = new SocialVisualAsset([
            'metadata' => [
                'story_style_preset' => 'premium_floral_signature',
            ],
        ]);

        $plan = $method->invoke(
            $service,
            $asset,
            [
                'template' => 'headline_cta',
                'headline' => 'Հատուկ պահերի համար',
                'subheadline' => 'Նրբագեղ ընտրություն',
                'cta' => 'Գրեք մեզ',
                'handle' => '@muse_flower_shop',
            ],
        );

        $this->assertSame('ai_story_design_v1', $plan['layout_version']);
        $this->assertSame('serif_bold', $plan['headline']['font']);
        $this->assertSame('divider_heart', $plan['decoration']['type']);
        $this->assertTrue($plan['cta']['enabled']);
        $this->assertSame('paper_plane', $plan['cta']['icon']);
        $this->assertTrue($plan['handle']['enabled']);
        $this->assertLessThanOrEqual(
            1000,
            $plan['headline']['region']['x']
                + $plan['headline']['region']['width'],
        );
        $this->assertLessThanOrEqual(
            1000,
            $plan['cta']['region']['y']
                + $plan['cta']['region']['height'],
        );
    }

    public function test_fallback_layout_changes_with_creative_direction(): void
    {
        $service = (new ReflectionClass(
            BuildAiStoryDesignPlan::class,
        ))->newInstanceWithoutConstructor();

        $method = new ReflectionMethod(
            BuildAiStoryDesignPlan::class,
            'fallback',
        );
        $method->setAccessible(true);

        $base = [
            'story_style_preset' => 'floral_brand_system',
        ];

        $leftAsset = new SocialVisualAsset([
            'metadata' => [
                ...$base,
                'creative_direction' => [
                    'layout_family' => 'left_aligned_editorial',
                ],
            ],
        ]);
        $centerAsset = new SocialVisualAsset([
            'metadata' => [
                ...$base,
                'creative_direction' => [
                    'layout_family' => 'centered_minimal',
                ],
            ],
        ]);

        $overlay = [
            'template' => 'headline_cta',
            'headline' => 'Headline',
            'subheadline' => 'Support',
            'cta' => 'Message us',
            'handle' => '@brand',
        ];

        $left = $method->invoke($service, $leftAsset, $overlay);
        $center = $method->invoke($service, $centerAsset, $overlay);

        $this->assertSame('left', $left['headline']['align']);
        $this->assertSame('center', $center['headline']['align']);
        $this->assertNotSame(
            $left['headline']['region'],
            $center['headline']['region'],
        );
        $this->assertFalse($center['support']['enabled']);
    }

    public function test_renderer_executes_design_plan_with_armenian_copy(): void
    {
        $reflection = new ReflectionClass(
            RenderStoryOverlayAsset::class,
        );
        $renderer = $reflection->newInstanceWithoutConstructor();

        $method = new ReflectionMethod(
            RenderStoryOverlayAsset::class,
            'drawAiStoryDesignPlan',
        );
        $method->setAccessible(true);

        $image = imagecreatetruecolor(1024, 1824);
        $background = imagecolorallocate($image, 238, 226, 216);
        imagefill($image, 0, 0, $background);

        $method->invoke(
            $renderer,
            $image,
            [
                'template' => 'headline_cta',
                'headline' => 'Հատուկ պահերի համար',
                'subheadline' => 'Նրբագեղ ընտրություն՝ հատուկ պահերի համար։',
                'cta' => 'Գրեք մեզ՝ առիթն ու գույները նշելով։',
                'handle' => '@muse_flower_shop',
                'poll_question' => '',
                'poll_options' => [],
            ],
            [
                'headline' => [
                    'region' => ['x' => 90, 'y' => 80, 'width' => 820, 'height' => 230],
                    'align' => 'center',
                    'font' => 'serif_bold',
                    'preferred_size' => 46,
                    'minimum_size' => 26,
                    'color' => '#8B4E54',
                ],
                'support' => [
                    'enabled' => true,
                    'region' => ['x' => 150, 'y' => 300, 'width' => 700, 'height' => 120],
                    'align' => 'center',
                    'font' => 'sans',
                    'preferred_size' => 24,
                    'minimum_size' => 15,
                    'color' => '#5A4A4D',
                ],
                'decoration' => [
                    'enabled' => true,
                    'type' => 'divider_heart',
                    'x' => 200,
                    'y' => 270,
                    'width' => 600,
                    'color' => '#D8A1A0',
                ],
                'cta' => [
                    'enabled' => true,
                    'region' => ['x' => 180, 'y' => 815, 'width' => 640, 'height' => 80],
                    'radius' => 48,
                    'fill_color' => '#DDA9A1',
                    'text_color' => '#5A3E46',
                    'font' => 'sans',
                    'preferred_size' => 25,
                    'minimum_size' => 15,
                    'icon' => 'paper_plane',
                    'icon_side' => 'left',
                    'icon_fill_color' => '#B96F68',
                    'icon_color' => '#FFF9F6',
                ],
                'handle' => [
                    'enabled' => true,
                    'region' => ['x' => 250, 'y' => 910, 'width' => 500, 'height' => 45],
                    'align' => 'center',
                    'font' => 'sans',
                    'preferred_size' => 19,
                    'minimum_size' => 13,
                    'color' => '#5A3E46',
                ],
                'poll' => [
                    'enabled' => false,
                    'region' => ['x' => 150, 'y' => 650, 'width' => 700, 'height' => 150],
                    'radius' => 28,
                    'fill_color' => '#FFF8F3',
                    'question_color' => '#5A3E46',
                    'option_fill_left' => '#EAB9BC',
                    'option_fill_right' => '#F3E4DE',
                    'option_text_color' => '#5A3E46',
                ],
            ],
            'hy',
        );

        ob_start();
        imagejpeg($image, null, 90);
        $bytes = ob_get_clean();
        imagedestroy($image);

        $this->assertIsString($bytes);
        $this->assertGreaterThan(1000, strlen($bytes));
        $info = getimagesizefromstring($bytes);
        $this->assertSame(1024, $info[0] ?? null);
        $this->assertSame(1824, $info[1] ?? null);
    }
}
