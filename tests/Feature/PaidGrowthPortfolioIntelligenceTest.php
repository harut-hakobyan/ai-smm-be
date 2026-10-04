<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\PaidGrowthPlan;
use App\Models\PaidGrowthPlanItem;
use App\Models\PaidGrowthRun;
use App\Models\Tenant;
use App\Services\Social\BuildPaidGrowthPortfolioIntelligence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class PaidGrowthPortfolioIntelligenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_no_direct_evidence_keeps_portfolio_in_learning_mode(): void
    {
        $tenant = $this->tenant('portfolio-learning');
        $plan = $this->plan($tenant);
        $this->item($tenant, $plan, 1, 'rose_bouquet', 'Rose Bouquet', 88, 82);
        $this->item($tenant, $plan, 2, 'flower_basket', 'Flower Basket', 76, 74);

        $result = app(BuildPaidGrowthPortfolioIntelligence::class)->apply(
            $tenant,
            $plan,
            [
                'attributed_orders' => 0,
                'attributed_order_executions' => 0,
                'profit_readiness' => ['ready_executions' => 0],
                'prediction_vs_actual' => [],
            ],
            10000,
            'AMD',
        );

        $this->assertSame('learning_only', $result['mode']);
        $this->assertSame(0.0, $result['actual_exploitation_share_percent']);
        $this->assertSame(100.0, $result['actual_exploration_share_percent']);
        $this->assertFalse($result['profit_optimization_ready']);

        $items = $plan->fresh()->items()->orderBy('sequence')->get();
        $this->assertSame(100.0, round((float) $items->sum('budget_share_percent'), 2));
        $this->assertSame(10000.0, round((float) $items->sum('suggested_daily_budget'), 2));
        $this->assertSame(0, $items->filter(
            static fn ($item): bool => data_get(
                $item->audience_constraints,
                'portfolio_intelligence.role',
            ) === 'exploit',
        )->count());
        foreach ($items as $item) {
            $this->assertNull(data_get(
                $item->audience_constraints,
                'portfolio_intelligence.expected_daily_contribution_after_ad_spend',
            ));
        }
    }

    public function test_profit_ready_evidence_enables_exploitation_and_keeps_exploration_reserve(): void
    {
        $tenant = $this->tenant('portfolio-profit');
        $plan = $this->plan($tenant);
        $rose = $this->item($tenant, $plan, 1, 'rose_bouquet', 'Rose Bouquet', 92, 90);
        $basket = $this->item($tenant, $plan, 2, 'flower_basket', 'Flower Basket', 81, 78);

        $rows = [
            $this->profitRow('rose_bouquet', 1, 1000, 5000, 2000),
            $this->profitRow('rose_bouquet', 1, 1000, 5000, 2000),
            $this->profitRow('rose_bouquet', 1, 1000, 5000, 2000),
        ];

        $result = app(BuildPaidGrowthPortfolioIntelligence::class)->apply(
            $tenant,
            $plan,
            [
                'attributed_orders' => 3,
                'attributed_order_executions' => 3,
                'profit_readiness' => ['ready_executions' => 3],
                'prediction_vs_actual' => $rows,
            ],
            10000,
            'AMD',
        );

        $this->assertSame('profit_optimized', $result['mode']);
        $this->assertSame(75.0, $result['actual_exploitation_share_percent']);
        $this->assertSame(25.0, $result['actual_exploration_share_percent']);
        $this->assertTrue($result['profit_optimization_ready']);

        $rose->refresh();
        $basket->refresh();

        $this->assertSame('exploit', data_get(
            $rose->audience_constraints,
            'portfolio_intelligence.role',
        ));
        $this->assertSame('explore', data_get(
            $basket->audience_constraints,
            'portfolio_intelligence.role',
        ));
        $this->assertSame(75.0, (float) $rose->budget_share_percent);
        $this->assertSame(25.0, (float) $basket->budget_share_percent);
        $this->assertSame(7500.0, (float) $rose->suggested_daily_budget);
        $this->assertSame(2500.0, (float) $basket->suggested_daily_budget);
        $this->assertTrue((bool) data_get(
            $rose->audience_constraints,
            'portfolio_intelligence.expected_contribution_ready',
        ));
        $this->assertSame(15000.0, (float) data_get(
            $rose->audience_constraints,
            'portfolio_intelligence.expected_daily_contribution_after_ad_spend',
        ));
    }

    public function test_counterfactual_research_first_prevents_exploitation_even_with_profit_evidence(): void
    {
        $tenant = $this->tenant('portfolio-critic');
        $plan = $this->plan($tenant);
        $rose = $this->item($tenant, $plan, 1, 'rose_bouquet', 'Rose Bouquet', 94, 92);
        $basket = $this->item($tenant, $plan, 2, 'flower_basket', 'Flower Basket', 72, 70);

        $constraints = $rose->audience_constraints;
        $constraints['counterfactual_critic'] = [
            'verdict' => 'research_first',
            'challenge_score' => 82,
        ];
        $rose->forceFill(['audience_constraints' => $constraints])->save();

        $rows = [
            $this->profitRow('rose_bouquet', 1, 1000, 5000, 2000),
            $this->profitRow('rose_bouquet', 1, 1000, 5000, 2000),
            $this->profitRow('rose_bouquet', 1, 1000, 5000, 2000),
        ];

        $result = app(BuildPaidGrowthPortfolioIntelligence::class)->apply(
            $tenant,
            $plan,
            [
                'attributed_orders' => 3,
                'attributed_order_executions' => 3,
                'profit_readiness' => ['ready_executions' => 3],
                'prediction_vs_actual' => $rows,
            ],
            10000,
            'AMD',
        );

        $rose->refresh();
        $basket->refresh();

        $this->assertNotSame('exploit', data_get(
            $rose->audience_constraints,
            'portfolio_intelligence.role',
        ));
        $this->assertFalse((bool) data_get(
            $rose->audience_constraints,
            'portfolio_intelligence.counterfactual_critic_allows_exploit',
        ));
        $this->assertSame('research_first', data_get(
            $rose->audience_constraints,
            'portfolio_intelligence.counterfactual_critic_verdict',
        ));
        $this->assertSame(0.0, $result['actual_exploitation_share_percent']);
        $this->assertSame(100.0, $result['actual_exploration_share_percent']);
    }

    private function tenant(string $slug): Tenant
    {
        return Tenant::query()->create([
            'name' => 'Portfolio Test',
            'slug' => $slug.'-'.uniqid(),
            'status' => 'active',
            'timezone' => 'Asia/Yerevan',
        ]);
    }

    private function plan(Tenant $tenant): PaidGrowthPlan
    {
        $run = PaidGrowthRun::query()->create([
            'tenant_id' => $tenant->id,
            'status' => 'completed',
            'trigger' => 'test',
            'request' => [],
            'context_snapshot' => [],
            'result' => [],
            'started_at' => now()->subMinute(),
            'completed_at' => now(),
        ]);

        return PaidGrowthPlan::query()->create([
            'tenant_id' => $tenant->id,
            'paid_growth_run_id' => $run->id,
            'status' => 'active',
            'execution_mode' => 'planning_only',
            'objective' => 'orders',
            'currency' => 'AMD',
            'suggested_daily_test_budget' => 10000,
            'max_daily_budget_guardrail' => 10000,
            'confidence' => 84,
            'rules' => [],
            'planned_at' => now(),
        ]);
    }

    private function item(
        Tenant $tenant,
        PaidGrowthPlan $plan,
        int $sequence,
        string $productKey,
        string $productName,
        float $priority,
        float $confidence,
    ): PaidGrowthPlanItem {
        return PaidGrowthPlanItem::query()->create([
            'tenant_id' => $tenant->id,
            'paid_growth_plan_id' => $plan->id,
            'sequence' => $sequence,
            'product_key' => $productKey,
            'product_name' => $productName,
            'commercial_goal' => 'direct_order',
            'primary_kpi' => 'orders',
            'audience_type' => 'broad_acquisition',
            'audience_hypothesis' => 'Portfolio test audience.',
            'audience_constraints' => [
                'decision_quality' => [
                    'prelaunch_simulation' => ['overall_score' => $priority],
                ],
                'meta_field_recommendations' => [
                    'age_range' => [
                        'value' => '25–44',
                        'confidence' => 80,
                        'verification_level' => 'directional',
                        'alternative_test' => '18–65+',
                    ],
                ],
                'counterfactual_critic' => [
                    'verdict' => 'approve',
                    'challenge_score' => 12,
                ],
            ],
            'creative_asset_ids' => [],
            'creative_direction' => 'Use real product media.',
            'destination' => 'instagram_dm',
            'optimization_goal' => 'messaging_conversation',
            'budget_share_percent' => 50,
            'priority_score' => $priority,
            'confidence' => $confidence,
            'readiness' => 'planning_only',
            'evidence' => [],
            'assumptions' => [],
            'safety_constraints' => [],
        ]);
    }

    /** @return array<string,mixed> */
    private function profitRow(
        string $productKey,
        int $orders,
        float $spend,
        float $revenue,
        float $contribution,
    ): array {
        return [
            'product_key' => $productKey,
            'currency' => 'AMD',
            'spend' => $spend,
            'attributed_order_count' => $orders,
            'reliable_attributed_revenue' => $revenue,
            'profit_ready' => true,
            'verified_gross_margin_percent' => 60,
            'estimated_contribution_after_ad_spend' => $contribution,
            'meta_fields' => ['age_range' => '25–44'],
        ];
    }
}
