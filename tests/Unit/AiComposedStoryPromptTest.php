<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Social\GenerateAiComposedStoryAsset;
use ReflectionClass;
use ReflectionMethod;
use Tests\TestCase;

final class AiComposedStoryPromptTest extends TestCase
{
    public function test_prompt_requests_background_photography_only(): void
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
            'BACKGROUND PHOTOGRAPH',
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
        $this->assertStringNotContainsString(
            'Հատուկ պահերի համար',
            $prompt,
        );
        $this->assertStringNotContainsString(
            'Գրեք մեզ՝ առիթն ու գույները նշելով։',
            $prompt,
        );
        $this->assertStringNotContainsString(
            '@muse_flower_shop',
            $prompt,
        );
        $this->assertStringContainsString(
            'DO NOT render any letters, words, numbers',
            $prompt,
        );
        $this->assertStringContainsString(
            'Headline character count:',
            $prompt,
        );
        $this->assertStringContainsString(
            'DO NOT draw CTA pills, buttons, boxes',
            $prompt,
        );
        $this->assertStringContainsString(
            'photography/composition only',
            $prompt,
        );
        $this->assertStringNotContainsString(
            'blank rounded CTA pill',
            $prompt,
        );
    }
}
