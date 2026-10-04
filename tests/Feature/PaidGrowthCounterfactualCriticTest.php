<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Social\BuildPaidGrowthCounterfactualCritic;
use Tests\TestCase;

final class PaidGrowthCounterfactualCriticTest extends TestCase
{
    public function test_strong_converged_plan_can_be_approved(): void
    {
        $result = app(BuildPaidGrowthCounterfactualCritic::class)->review([
            'product_key' => 'premium_rose_bouquet',
            'meta_fields' => [
                'age_range' => [
                    'value' => '25–44',
                    'verification_level' => 'verified',
                    'confidence' => 90,
                ],
                'placements' => [
                    'value' => 'Instagram Feed + Stories',
                    'verification_level' => 'verified',
                    'confidence' => 88,
                ],
            ],
            'decision_quality' => [
                'research_gaps' => [],
                'evidence_contradictions' => [],
                'prelaunch_simulation' => [
                    'overall_score' => 90,
                    'challenger_tests' => [],
                ],
            ],
            'specialist_council' => [
                'disagreement_detected' => false,
                'score_spread' => 12,
                'recommended_next_experiment' => null,
            ],
            'product_audience' => ['ready' => true],
            'creative_audience_intelligence' => [
                'ready' => true,
                'ranked_assets' => [['asset_id' => 10]],
            ],
            'competitor_intelligence' => ['ready' => false],
            'occasion_intelligence' => ['ready' => false],
            'paid_growth_learning' => [
                'ready' => true,
                'measured_executions' => 5,
                'attributed_orders' => 3,
                'reliable_field_patterns' => [],
            ],
            'hypothesis_memory' => ['hypotheses' => []],
            'conversation_commerce' => [
                'ready' => true,
                'lost_sale_reasons' => [],
            ],
            'readiness' => 'planning_only',
        ]);

        $this->assertSame('approve', $result['verdict']);
        $this->assertLessThan(28, $result['challenge_score']);
        $this->assertSame('counterfactual_critic', $result['agent']);
        $this->assertTrue($result['rules']['adversarial_review']);
        $this->assertTrue($result['rules']['no_extra_llm_call']);
    }

    public function test_conflicts_and_funnel_leaks_force_research_first(): void
    {
        $result = app(BuildPaidGrowthCounterfactualCritic::class)->review([
            'product_key' => 'premium_rose_bouquet',
            'meta_fields' => [
                'age_range' => [
                    'value' => '18–65+',
                    'verification_level' => 'hypothesis',
                    'confidence' => 55,
                ],
            ],
            'decision_quality' => [
                'research_gaps' => [[
                    'field_key' => 'age_range',
                    'level' => 'hypothesis',
                    'reason' => 'Age narrowing is not sufficiently supported.',
                ]],
                'evidence_contradictions' => [[
                    'field_key' => 'age_range',
                    'type' => 'selected_vs_external_market',
                    'selected_value' => '18–65+',
                    'other_value' => '25–44',
                    'strength' => 'strong_external',
                ]],
                'prelaunch_simulation' => [
                    'overall_score' => 55,
                    'challenger_tests' => [[
                        'field_key' => 'age_range',
                        'current_value' => '18–65+',
                        'challenger' => '25–44',
                    ]],
                ],
            ],
            'specialist_council' => [
                'disagreement_detected' => true,
                'score_spread' => 38,
                'recommended_next_experiment' => [
                    'field_key' => 'age_range',
                    'control_value' => '18–65+',
                    'challenger' => '25–44',
                    'decision_rule' => 'Prefer attributed orders.',
                ],
            ],
            'product_audience' => ['ready' => false, 'reason' => 'Weak product-specific evidence.'],
            'creative_audience_intelligence' => [
                'ready' => true,
                'ranked_assets' => [['asset_id' => 10], ['asset_id' => 11]],
            ],
            'competitor_intelligence' => ['ready' => true],
            'occasion_intelligence' => ['ready' => true],
            'paid_growth_learning' => [
                'ready' => false,
                'measured_executions' => 0,
                'attributed_orders' => 0,
                'reliable_field_patterns' => [],
            ],
            'hypothesis_memory' => ['hypotheses' => []],
            'conversation_commerce' => [
                'ready' => true,
                'lost_sale_reasons' => [[
                    'reason' => 'price_too_high',
                    'share_percent' => 45,
                    'evidence_level' => 'strong_internal_signal',
                ]],
            ],
            'readiness' => 'planning_only',
        ]);

        $this->assertSame('research_first', $result['verdict']);
        $this->assertGreaterThanOrEqual(68, $result['challenge_score']);
        $this->assertNotEmpty($result['plan_can_be_wrong_because']);
        $this->assertNotEmpty($result['cheaper_alternative_tests']);
        $this->assertStringContainsString(
            'Collect the missing/contradictory evidence',
            $result['required_actions'][0],
        );
    }

    public function test_missing_real_creative_blocks_execution_approval(): void
    {
        $result = app(BuildPaidGrowthCounterfactualCritic::class)->review([
            'product_key' => 'premium_rose_bouquet',
            'meta_fields' => [],
            'decision_quality' => [
                'research_gaps' => [],
                'evidence_contradictions' => [],
                'prelaunch_simulation' => ['overall_score' => 60],
            ],
            'specialist_council' => [
                'disagreement_detected' => false,
                'recommended_next_experiment' => null,
            ],
            'product_audience' => ['ready' => true],
            'creative_audience_intelligence' => [
                'ready' => false,
                'reason' => 'No real matching asset is available.',
            ],
            'competitor_intelligence' => ['ready' => false],
            'occasion_intelligence' => ['ready' => false],
            'paid_growth_learning' => [
                'ready' => false,
                'measured_executions' => 0,
                'attributed_orders' => 0,
            ],
            'hypothesis_memory' => ['hypotheses' => []],
            'conversation_commerce' => ['ready' => false],
            'readiness' => 'waiting_for_asset',
        ]);

        $this->assertSame('block', $result['verdict']);
        $this->assertStringContainsString(
            'Do not approve',
            $result['required_actions'][0],
        );
    }
}
