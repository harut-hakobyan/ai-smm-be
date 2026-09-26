<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Social\GenerateAiComposedStoryAsset;
use ReflectionClass;
use ReflectionMethod;
use Tests\TestCase;

final class AiComposedStoryPromptTest extends TestCase
{
    public function test_prompt_requests_complete_ai_composed_story_with_exact_copy(): void
    {
        $service = (new ReflectionClass(
            GenerateAiComposedStoryAsset::class,
        ))->newInstanceWithoutConstructor();

        $method = new ReflectionMethod(
            GenerateAiComposedStoryAsset::class,
            'prompt',
        );
        $method->setAccessible(true);

        $prompt = $method->invoke(
            $service,
            'hy',
            'Premium bouquet Story',
            'A meaningful gift',
            'People choosing flowers',
            [
                'template' => 'headline_cta',
                'eyebrow' => '',
                'headline' => 'Հատուկ պահերի համար',
                'subheadline' => '',
                'cta' => 'Գրեք մեզ՝ առիթն ու գույները նշելով։',
                'handle' => '@muse_flower_shop',
                'poll_question' => '',
                'poll_options' => [],
            ],
            'floral_brand_system',
            [
                'style_family' => 'dark_dramatic',
                'composition_family' => 'right_weighted_subject',
                'palette_family' => 'berry_plum_taupe',
                'lighting_family' => 'moody_directional',
                'layout_family' => 'asymmetric_right_subject',
                'art_direction' => 'Dramatic premium floral campaign.',
                'recently_avoided' => ['romantic_pastel'],
            ],
            [],
        );

        $this->assertStringContainsString(
            'FINAL finished Instagram Story',
            $prompt,
        );
        $this->assertStringContainsString(
            'Brand system: premium florist',
            $prompt,
        );
        $this->assertStringContainsString(
            'PER-STORY CREATIVE DIRECTION',
            $prompt,
        );
        $this->assertStringContainsString(
            'Style family: dark_dramatic',
            $prompt,
        );
        $this->assertStringContainsString(
            'HEADLINE: Հատուկ պահերի համար',
            $prompt,
        );
        $this->assertStringContainsString(
            'CTA: Գրեք մեզ՝ առիթն ու գույները նշելով։',
            $prompt,
        );
        $this->assertStringContainsString(
            'HANDLE: @muse_flower_shop',
            $prompt,
        );
        $this->assertStringContainsString(
            'Render every non-empty requested text field below visibly and exactly once, verbatim',
            $prompt,
        );
        $this->assertStringContainsString(
            'proper Armenian script',
            $prompt,
        );
        $this->assertStringContainsString(
            'No later GD/FFmpeg/local text overlay will be applied',
            $prompt,
        );
        $this->assertStringNotContainsString(
            'BACKGROUND PHOTOGRAPH ONLY',
            $prompt,
        );
    }
}
