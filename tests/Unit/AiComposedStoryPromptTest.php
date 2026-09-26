<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Social\GenerateAiComposedStoryAsset;
use ReflectionClass;
use ReflectionMethod;
use Tests\TestCase;

final class AiComposedStoryPromptTest extends TestCase
{
    public function test_prompt_requests_finished_premium_story_with_exact_armenian_copy(): void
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
            'premium_floral_signature',
            [],
        );

        $this->assertStringContainsString(
            'FINAL FINISHED STORY CREATIVE',
            $prompt,
        );
        $this->assertStringContainsString(
            'premium luxury florist Instagram Story',
            $prompt,
        );
        $this->assertStringContainsString(
            'Հատուկ պահերի համար',
            $prompt,
        );
        $this->assertStringContainsString(
            'Գրեք մեզ՝ առիթն ու գույները նշելով։',
            $prompt,
        );
        $this->assertStringContainsString(
            '@muse_flower_shop',
            $prompt,
        );
        $this->assertStringContainsString(
            'Do not translate, paraphrase, shorten',
            $prompt,
        );
    }
}
