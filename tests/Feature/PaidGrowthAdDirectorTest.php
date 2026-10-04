<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\PaidGrowthPlan;
use App\Models\PaidGrowthPlanItem;
use App\Models\PaidGrowthRun;
use App\Models\Tenant;
use App\Services\Social\BuildPaidGrowthAdDirector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class PaidGrowthAdDirectorTest extends TestCase
{
    use RefreshDatabase;

    public function test_director_runs_converged_exploit_item_and_tests_uncertain_item(): void
    {
        $tenant = $this->tenant('director-converged');
        $plan = $this->plan($tenant);
        $runItem = $this->item(
            $tenant,
            $plan,
            1,
            'premium_rose_bouquet',
            'Premium Rose Bouquet',
            critic: 'approve',
            portfolioRole: 'exploit',
            exploitAllowed: true,
            prelaunch: 88,
            councilStatus: 'aligned',
            readiness: 'planning_only',
        );
        $testItem = $this->item(
            $tenant,
            $plan,
            2,
            'flower_basket',
            'Flower Basket',
            critic: 'approve_with_test',
            portfolioRole: 'explore',
            exploitAllowed: false,
            prelaunch: 72,
            councilStatus: 'mixed_but_testable',
            readiness: 'planning_only',
        );

        $result = app(BuildPaidGrowthAdDirector::class)->apply(
            $tenant,
            $plan,
            $this->learning(),
            ['hypotheses' => []],
            ['ready' => false],
            10000,
            true,
        );

        $runItem->refresh();
        $testItem->refresh();

        $this->assertSame('run', data_get(
            $runItem->audience_constraints,
            'ad_director.decision',
        ));
        $this->assertTrue((bool) data_get(
            $runItem->audience_constraints,
            'ad_director.gate.exploit_allowed',
        ));
        $this->assertSame('test', data_get(
            $testItem->audience_constraints,
            'ad_director.decision',
        ));
        $this->assertFalse((bool) data_get(
            $testItem->audience_constraints,
            'ad_director.gate.exploit_allowed',
        ));
        $this->assertTrue((float) $runItem->budget_share_percent > 0);
        $this->assertTrue((float) $testItem->budget_share_percent > 0);
        $this->assertEqualsWithDelta(
            100.0,
            (float) $runItem->budget_share_percent + (float) $testItem->budget_share_percent,
            0.02,
        );
        $this->assertSame('run', $result['decision']);
        $this->assertSame('run', data_get($plan->refresh()->rules, 'ad_director.decision'));
    }

    public function test_director_removes_budget_from_research_and_block_items(): void
    {
        $tenant = $this->tenant('director-veto');
        $plan = $this->plan($tenant);
        $research = $this->item(
            $tenant,
            $plan,
            1,
            'rose_bouquet',
            'Rose Bouquet',
            critic: 'research_first',
            portfolioRole: 'explore',
            exploitAllowed: false,
            prelaunch: 55,
            councilStatus: 'research_first',
            readiness: 'planning_only',
        );
        $blocked = $this->item(
            $tenant,
            $plan,
            2,
            'white_bouquet',
            'White Bouquet',
            critic: 'block',
            portfolioRole: 'explore',
            exploitAllowed: false,
            prelaunch: 45,
            councilStatus: 'research_first',
            readiness: 'waiting_for_asset',
        );

        $result = app(BuildPaidGrowthAdDirector::class)->apply(
            $tenant,
            $plan,
            $this->learning(ready: false),
            ['hypotheses' => []],
            ['ready' => false],
            10000,
            true,
        );

        $research->refresh();
        $blocked->refresh();

        $this->assertSame('research', data_get(
            $research->audience_constraints,
            'ad_director.decision',
        ));
        $this->assertSame('block', data_get(
            $blocked->audience_constraints,
            'ad_director.decision',
        ));
        $this->assertSame(0.0, (float) $research->budget_share_percent);
        $this->assertSame(0.0, (float) $blocked->budget_share_percent);
        $this->assertFalse((bool) data_get(
            $research->audience_constraints,
            'ad_director.gate.ad_draft_allowed',
        ));
        $this->assertFalse((bool) data_get(
            $blocked->audience_constraints,
            'ad_director.gate.ad_draft_allowed',
        ));
        $this->assertSame('research', $result['decision']);
    }

    private function tenant(string $slug): Tenant
    {
        return Tenant::query()->create([
            'name' => ucwords(str_replace('-', ' ', $slug)),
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
            'confidence' => 85,
            'summary' => 'Ad Director regression plan.',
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
        string $critic,
        string $portfolioRole,
        bool $exploitAllowed,
        float $prelaunch,
        string $councilStatus,
        string $readiness,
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
            'audience_hypothesis' => 'Commercial Yerevan gift buyers.',
            'audience_constraints' => [
                'counterfactual_critic' => [
                    'verdict' => $critic,
                    'challenge_score' => match ($critic) {
                        'approve' => 12,
                        'approve_with_test' => 38,
                        'research_first' => 75,
                        'block' => 95,
                        default => 60,
                    },
                    'required_actions' => [],
                    'plan_can_be_wrong_because' => [],
                ],
                'specialist_council' => [
                    'consensus_score' => $councilStatus === 'aligned' ? 86 : 68,
                    'consensus_status' => $councilStatus,
                    'recommended_next_experiment' => $critic === 'approve_with_test'
                        ? [
                            'field_key' => 'age_range',
                            'control_value' => '25–44',
                            'challenger' => '18–65+',
                        ]
                        : null,
                ],
                'decision_quality' => [
                    'research_gaps' => [],
                    'evidence_contradictions' => [],
                    'prelaunch_simulation' => [
                        'overall_score' => $prelaunch,
                    ],
                ],
                'portfolio_intelligence' => [
                    'role' => $portfolioRole,
                    'expected_value_score' => $portfolioRole === 'exploit' ? 88 : 66,
                    'counterfactual_critic_allows_exploit' => $exploitAllowed,
                ],
                'meta_field_recommendations' => [
                    'age_range' => [
                        'value' => '25–44',
                        'verification_level' => 'verified',
                        'confidence' => 88,
                    ],
                ],
            ],
            'creative_asset_ids' => [100 + $sequence],
            'creative_direction' => 'Use real tenant media.',
            'destination' => 'instagram_dm',
            'optimization_goal' => 'messaging_conversation',
            'suggested_daily_budget' => 5000,
            'budget_share_percent' => 50,
            'priority_score' => $portfolioRole === 'exploit' ? 90 : 74,
            'confidence' => $portfolioRole === 'exploit' ? 88 : 72,
            'readiness' => $readiness,
            'evidence' => [],
            'assumptions' => [],
            'safety_constraints' => [],
        ]);
    }

    /** @return array<string,mixed> */
    private function learning(bool $ready = true): array
    {
        return [
            'ready' => $ready,
            'measured_executions' => $ready ? 6 : 0,
            'attributed_orders' => $ready ? 4 : 0,
        ];
    }
}
