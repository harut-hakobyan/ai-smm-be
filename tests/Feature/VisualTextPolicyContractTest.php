<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Social\GenerateTenantVisualAsset;
use App\Services\Social\ReviewTenantVisualAsset;
use ReflectionMethod;
use Tests\TestCase;

final class VisualTextPolicyContractTest extends TestCase
{
    public function test_visual_creator_and_critic_share_the_textless_base_image_contract(): void
    {
        $creator = app(GenerateTenantVisualAsset::class);
        $promptMethod = new ReflectionMethod($creator, 'prompt');

        $prompt = $promptMethod->invoke(
            $creator,
            'photo',
            'Branded checklist card with a headline and three questions.',
            'Help travelers decide what fits them.',
            'Travelers planning Armenia',
            ['business_name' => 'Tour Armenia'],
            [],
        );

        $this->assertStringContainsString('TEXT-FREE base composition', $prompt);
        $this->assertStringContainsString('Do not imitate copy with fake words', $prompt);
        $this->assertStringContainsString('later verified text-overlay stage', $prompt);

        $critic = app(ReviewTenantVisualAsset::class);
        $instructionsMethod = new ReflectionMethod($critic, 'instructions');
        $instructions = $instructionsMethod->invoke($critic);

        $this->assertStringContainsString('textless_base_image', $instructions);
        $this->assertStringContainsString('NEVER penalize the absence', $instructions);
        $this->assertStringContainsString('Do not demand visible copy', $instructions);
    }

    public function test_visual_revision_budget_defaults_to_two(): void
    {
        $this->assertSame(2, config('social.openai.visual.max_revisions'));
    }
}
