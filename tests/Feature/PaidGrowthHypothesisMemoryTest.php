<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\PaidGrowthPlan;
use App\Models\PaidGrowthPlanItem;
use App\Models\PaidGrowthRun;
use App\Models\Tenant;
use App\Services\Social\SyncPaidGrowthHypothesisMemory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class PaidGrowthHypothesisMemoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_bayesian_memory_requires_enough_evidence_before_supporting_challenger(): void
    {
        $tenant = Tenant::query()->create([
            'name' => 'Hypothesis Shop',
            'slug' => 'hypothesis-shop-'.uniqid(),
            'status' => 'active',
            'timezone' => 'Asia/Yerevan',
        ]);

        $plan = $this->plan($tenant, 'rose_bouquet');
        $service = app(SyncPaidGrowthHypothesisMemory::class);

        $small = $this->learning([
            $this->observation('rose_bouquet', '18–65+', false),
            $this->observation('rose_bouquet', '25–44', true),
        ]);
        $service->sync($tenant, $plan, $small);

        $first = $service->build($tenant)['hypotheses'][0];
        $this->assertSame('testing', $first['status']);
        $this->assertSame(2, $first['evidence_count']);
        $this->assertGreaterThan(50, $first['probability_percent']);

        $enough = $this->learning([
            $this->observation('rose_bouquet', '18–65+', false),
            $this->observation('rose_bouquet', '18–65+', false),
            $this->observation('rose_bouquet', '18–65+', false),
            $this->observation('rose_bouquet', '18–65+', true),
            $this->observation('rose_bouquet', '25–44', true),
            $this->observation('rose_bouquet', '25–44', true),
            $this->observation('rose_bouquet', '25–44', true),
            $this->observation('rose_bouquet', '25–44', true),
        ]);
        $service->sync($tenant, $plan, $enough);

        $second = $service->build($tenant)['hypotheses'][0];
        $this->assertSame('supported', $second['status']);
        $this->assertSame('direct_attributed_order', $second['outcome_metric']);
        $this->assertSame(8, $second['evidence_count']);
        $this->assertSame(4, $second['control_trials']);
        $this->assertSame(1, $second['control_successes']);
        $this->assertSame(4, $second['challenger_trials']);
        $this->assertSame(4, $second['challenger_successes']);
        $this->assertGreaterThanOrEqual(80, $second['probability_percent']);
    }

    private function plan(Tenant $tenant, string $productKey): PaidGrowthPlan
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

        $plan = PaidGrowthPlan::query()->create([
            'tenant_id' => $tenant->id,
            'paid_growth_run_id' => $run->id,
            'status' => 'active',
            'execution_mode' => 'planning_only',
            'objective' => 'orders',
            'confidence' => 80,
            'rules' => [],
            'planned_at' => now(),
        ]);

        PaidGrowthPlanItem::query()->create([
            'tenant_id' => $tenant->id,
            'paid_growth_plan_id' => $plan->id,
            'sequence' => 1,
            'product_key' => $productKey,
            'product_name' => 'Premium Rose Bouquet',
            'commercial_goal' => 'direct_order',
            'primary_kpi' => 'orders',
            'audience_type' => 'broad_acquisition',
            'audience_hypothesis' => 'Test age range.',
            'audience_constraints' => [
                'specialist_council' => [
                    'recommended_next_experiment' => [
                        'field_key' => 'age_range',
                        'control_value' => '18–65+',
                        'challenger' => '25–44',
                        'causal_status' => 'not_established',
                        'test_rule' => 'Change only age range.',
                        'decision_rule' => 'Prefer attributed orders.',
                    ],
                ],
            ],
            'creative_asset_ids' => [],
            'creative_direction' => 'Use real media.',
            'destination' => 'instagram_dm',
            'optimization_goal' => 'messaging_conversation',
            'budget_share_percent' => 100,
            'priority_score' => 80,
            'confidence' => 80,
            'readiness' => 'planning_only',
            'evidence' => [],
            'assumptions' => [],
            'safety_constraints' => [],
        ]);

        return $plan;
    }

    /** @param list<array<string,mixed>> $rows */
    private function learning(array $rows): array
    {
        return ['prediction_vs_actual' => $rows];
    }

    /** @return array<string,mixed> */
    private function observation(string $productKey, string $ageRange, bool $success): array
    {
        return [
            'product_key' => $productKey,
            'meta_fields' => ['age_range' => $ageRange],
            'attributed_order_count' => $success ? 1 : 0,
            'purchase_actions' => $success ? 1 : 0,
            'lead_actions' => $success ? 1 : 0,
            'message_conversations' => $success ? 1 : 0,
        ];
    }
}
