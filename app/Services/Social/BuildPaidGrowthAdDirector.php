<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\PaidGrowthPlan;
use App\Models\PaidGrowthPlanItem;
use App\Models\Tenant;
use Illuminate\Support\Collection;

final class BuildPaidGrowthAdDirector
{
    /**
     * @param array<string,mixed> $learning
     * @param array<string,mixed> $hypothesisMemory
     * @param array<string,mixed> $conversationCommerce
     * @return array<string,mixed>
     */
    public function apply(
        Tenant $tenant,
        PaidGrowthPlan $plan,
        array $learning,
        array $hypothesisMemory,
        array $conversationCommerce,
        ?float $dailyBudget,
        bool $metaConnectionReady,
    ): array {
        if ((int) $plan->tenant_id !== (int) $tenant->id) {
            return $this->emptyResult('tenant_mismatch');
        }

        $plan->loadMissing('items');
        $decisions = $plan->items
            ->map(fn (PaidGrowthPlanItem $item): array => $this->itemDecision(
                $item,
                $learning,
                $hypothesisMemory,
                $conversationCommerce,
                $dailyBudget,
                $metaConnectionReady,
            ))
            ->values();

        $this->applyBudgetDirection($plan, $decisions, $dailyBudget);
        $plan->refresh()->load('items');

        $counts = $decisions->pluck('decision')->countBy()->all();
        $planDecision = $this->planDecision($counts);
        $priority = $decisions
            ->sortByDesc(static fn (array $row): array => [
                $row['decision'] === 'run' ? 5 : ($row['decision'] === 'test' ? 4 : ($row['decision'] === 'research' ? 3 : ($row['decision'] === 'hold' ? 2 : 1))),
                $row['director_score'],
            ])
            ->values()
            ->map(static fn (array $row): array => [
                'plan_item_id' => $row['plan_item_id'],
                'product_name' => $row['product_name'],
                'decision' => $row['decision'],
                'director_score' => $row['director_score'],
                'reason' => $row['reason'],
            ])
            ->all();

        $result = [
            'agent' => 'ad_director',
            'decision' => $planDecision,
            'director_score' => $decisions->isNotEmpty()
                ? round((float) $decisions->avg('director_score'), 2)
                : 0.0,
            'items' => $decisions->all(),
            'priority_order' => $priority,
            'decision_counts' => $counts,
            'execution_policy' => [
                'run' => 'Eligible to continue into the existing human-approved draft/execution flow when all Meta, budget, product and media gates are satisfied.',
                'test' => 'Eligible only as a controlled test. Do not treat as proven or exploit-ready.',
                'research' => 'Do not build an ad draft until the named evidence gap or contradiction is resolved.',
                'hold' => 'Commercial idea may be valid, but wait for a missing operational prerequisite such as budget, timing or Meta capability.',
                'block' => 'Do not proceed until the blocking issue is removed.',
            ],
            'rules' => [
                'top_level_paid_media_orchestrator' => true,
                'uses_existing_specialist_evidence' => true,
                'no_extra_llm_call' => true,
                'counterfactual_critic_can_veto_run' => true,
                'portfolio_role_is_input_not_authority' => true,
                'human_approval_still_required' => true,
                'real_money_activation_still_separate' => true,
                'raw_dm_text_not_used' => true,
                'customer_identity_not_used' => true,
            ],
        ];

        $rules = is_array($plan->rules) ? $plan->rules : [];
        $rules['ad_director'] = $result;
        $plan->forceFill(['rules' => $rules])->save();

        return $result;
    }

    /** @return array<string,mixed> */
    private function itemDecision(
        PaidGrowthPlanItem $item,
        array $learning,
        array $hypothesisMemory,
        array $conversationCommerce,
        ?float $dailyBudget,
        bool $metaConnectionReady,
    ): array {
        $constraints = is_array($item->audience_constraints)
            ? $item->audience_constraints
            : [];
        $critic = is_array(data_get($constraints, 'counterfactual_critic'))
            ? data_get($constraints, 'counterfactual_critic')
            : [];
        $council = is_array(data_get($constraints, 'specialist_council'))
            ? data_get($constraints, 'specialist_council')
            : [];
        $decisionQuality = is_array(data_get($constraints, 'decision_quality'))
            ? data_get($constraints, 'decision_quality')
            : [];
        $portfolio = is_array(data_get($constraints, 'portfolio_intelligence'))
            ? data_get($constraints, 'portfolio_intelligence')
            : [];
        $metaFields = collect((array) data_get(
            $constraints,
            'meta_field_recommendations',
            [],
        ))->filter(static fn ($row): bool => is_array($row));

        $criticVerdict = (string) ($critic['verdict'] ?? 'unreviewed');
        $criticChallenge = $this->score($critic['challenge_score'] ?? null, 65.0);
        $prelaunch = $this->score(data_get(
            $decisionQuality,
            'prelaunch_simulation.overall_score',
        ), 50.0);
        $councilScore = $this->score($council['consensus_score'] ?? null, 50.0);
        $portfolioScore = $this->score($portfolio['expected_value_score'] ?? null, 50.0);
        $portfolioRole = (string) ($portfolio['role'] ?? 'explore');
        $portfolioExploitAllowed = ($portfolio['counterfactual_critic_allows_exploit'] ?? false) === true;
        $learningScore = ($learning['ready'] ?? false) === true ? 82.0 : 40.0;
        $readinessScore = match ((string) $item->readiness) {
            'planning_only' => 100.0,
            'needs_meta_capability' => 62.0,
            'waiting_for_asset' => 15.0,
            default => 45.0,
        };
        $hypothesisScore = $this->hypothesisScore(
            (string) $item->product_key,
            $hypothesisMemory,
        );
        $conversationScore = ($conversationCommerce['ready'] ?? false) === true
            ? min(90.0, 50.0 + ((float) ($conversationCommerce['qualified_to_order_percent'] ?? 0) * 0.8))
            : 45.0;

        $directorScore = round(max(0.0, min(
            100.0,
            ($prelaunch * 0.23)
            + ($councilScore * 0.14)
            + ($portfolioScore * 0.19)
            + ((100.0 - $criticChallenge) * 0.20)
            + ($learningScore * 0.08)
            + ($readinessScore * 0.08)
            + ($hypothesisScore * 0.05)
            + ($conversationScore * 0.03),
        )), 2);

        $blockedFields = $metaFields->filter(static fn (array $field): bool =>
            (string) ($field['verification_level'] ?? '') === 'blocked'
        );
        $researchGaps = collect((array) ($decisionQuality['research_gaps'] ?? []))
            ->filter(static fn ($row): bool => is_array($row));
        $contradictions = collect((array) ($decisionQuality['evidence_contradictions'] ?? []))
            ->filter(static fn ($row): bool => is_array($row));
        $highCriticRisks = collect((array) ($critic['plan_can_be_wrong_because'] ?? []))
            ->filter(static fn ($row): bool => is_array($row))
            ->where('severity', 'high')
            ->count();

        $budgetReady = $dailyBudget !== null
            && $dailyBudget > 0
            && is_numeric($item->suggested_daily_budget)
            && (float) $item->suggested_daily_budget > 0;
        $operationalHold = (string) $item->readiness === 'needs_meta_capability'
            || ! $metaConnectionReady
            || ! $budgetReady;

        $decision = 'test';
        $reason = 'Use as a controlled test while collecting stronger first-party evidence.';
        $requiredActions = collect();

        if ((string) $item->readiness === 'waiting_for_asset'
            || $criticVerdict === 'block'
            || $blockedFields->isNotEmpty()) {
            $decision = 'block';
            $reason = 'A blocking creative/evidence condition prevents safe progression.';
        } elseif ($criticVerdict === 'research_first'
            || $contradictions->count() >= 2
            || $highCriticRisks >= 2
            || $researchGaps->where('level', 'blocked')->isNotEmpty()) {
            $decision = 'research';
            $reason = 'Resolve contradictory or missing evidence before spending budget.';
        } elseif ($criticVerdict === 'approve_with_test') {
            $decision = 'test';
            $reason = 'Counterfactual Critic explicitly requires a controlled test before exploitation.';
        } elseif ($criticVerdict === 'approve'
            && $portfolioRole === 'exploit'
            && $portfolioExploitAllowed
            && $prelaunch >= 75
            && in_array((string) ($council['consensus_status'] ?? ''), ['aligned', 'mixed_but_testable'], true)
            && ! $operationalHold) {
            $decision = 'run';
            $reason = 'Evidence, critic, specialist consensus and portfolio exploitation signals converge sufficiently for the human-approved execution flow.';
        } elseif ($criticVerdict === 'approve' && $operationalHold) {
            $decision = 'hold';
            $reason = 'Strategy is acceptable, but an operational prerequisite is missing before execution preparation.';
        } elseif ($criticVerdict === 'approve' && $portfolioRole !== 'exploit') {
            $decision = 'test';
            $reason = 'Strategy passes review but is not yet an exploitation candidate; keep it in controlled learning.';
        } elseif ($criticVerdict === 'unreviewed') {
            $decision = 'research';
            $reason = 'Legacy or incomplete item has no Counterfactual Critic verdict; review is required before progression.';
        }

        if (! $budgetReady) {
            $requiredActions->push('Supply an owner-approved numeric daily budget guardrail before paid execution.');
        }
        if (! $metaConnectionReady || (string) $item->readiness === 'needs_meta_capability') {
            $requiredActions->push('Resolve the required Meta Ads capability/account prerequisites.');
        }
        foreach ((array) ($critic['required_actions'] ?? []) as $action) {
            if (is_string($action) && trim($action) !== '') {
                $requiredActions->push(trim($action));
            }
        }
        foreach ($blockedFields->keys() as $key) {
            $requiredActions->push('Resolve blocked Meta field: '.str_replace('_', ' ', (string) $key).'.');
        }

        $test = is_array(data_get($council, 'recommended_next_experiment'))
            ? data_get($council, 'recommended_next_experiment')
            : null;

        $director = [
            'agent' => 'ad_director',
            'decision' => $decision,
            'director_score' => $directorScore,
            'reason' => $reason,
            'inputs' => [
                'critic_verdict' => $criticVerdict,
                'critic_challenge_score' => round($criticChallenge, 2),
                'specialist_consensus_score' => round($councilScore, 2),
                'specialist_consensus_status' => $council['consensus_status'] ?? null,
                'prelaunch_score' => round($prelaunch, 2),
                'portfolio_role' => $portfolioRole,
                'portfolio_expected_value_score' => round($portfolioScore, 2),
                'portfolio_exploit_allowed' => $portfolioExploitAllowed,
                'learning_ready' => ($learning['ready'] ?? false) === true,
                'measured_executions' => (int) ($learning['measured_executions'] ?? 0),
                'attributed_orders' => (int) ($learning['attributed_orders'] ?? 0),
                'hypothesis_score' => round($hypothesisScore, 2),
                'conversation_commerce_ready' => ($conversationCommerce['ready'] ?? false) === true,
                'meta_connection_ready' => $metaConnectionReady,
                'budget_ready' => $budgetReady,
            ],
            'recommended_test' => $test,
            'required_actions' => $requiredActions->filter()->unique()->values()->take(12)->all(),
            'gate' => [
                'ad_draft_allowed' => in_array($decision, ['run', 'test'], true),
                'exploit_allowed' => $decision === 'run',
                'execution_package_allowed' => $decision === 'run' || $decision === 'test',
                'real_money_activation_allowed' => false,
            ],
            'rules' => [
                'counterfactual_critic_has_veto_power' => true,
                'run_requires_convergent_evidence' => true,
                'test_is_not_proof' => true,
                'research_hold_block_cannot_build_new_ad_draft' => true,
                'human_approval_still_required' => true,
                'existing_meta_safety_gates_still_apply' => true,
            ],
        ];

        $constraints['ad_director'] = $director;
        $safety = is_array($item->safety_constraints) ? $item->safety_constraints : [];
        $safety['ad_director_reviewed'] = true;
        $safety['ad_director_decision'] = $decision;
        $safety['ad_director_allows_ad_draft'] = $director['gate']['ad_draft_allowed'];
        $safety['ad_director_allows_exploit'] = $director['gate']['exploit_allowed'];

        $item->forceFill([
            'audience_constraints' => $constraints,
            'safety_constraints' => $safety,
        ])->save();

        return [
            'plan_item_id' => $item->id,
            'product_name' => $item->product_name,
            ...$director,
        ];
    }

    private function applyBudgetDirection(
        PaidGrowthPlan $plan,
        Collection $decisions,
        ?float $dailyBudget,
    ): void {
        $eligible = $decisions->filter(static fn (array $row): bool =>
            in_array($row['decision'], ['run', 'test'], true)
        );

        $weights = $eligible->mapWithKeys(static function (array $row): array {
            $base = max(1.0, (float) data_get($row, 'inputs.portfolio_expected_value_score', 50.0));
            $decisionMultiplier = $row['decision'] === 'run' ? 1.15 : 0.90;
            $scoreMultiplier = max(0.40, (float) $row['director_score'] / 100.0);
            return [(int) $row['plan_item_id'] => $base * $decisionMultiplier * $scoreMultiplier];
        });
        $totalWeight = (float) $weights->sum();

        foreach ($plan->items as $item) {
            $decision = $decisions->firstWhere('plan_item_id', $item->id);
            $allowed = is_array($decision)
                && in_array($decision['decision'], ['run', 'test'], true)
                && $totalWeight > 0;
            $share = $allowed
                ? round(((float) $weights->get($item->id, 0.0) / $totalWeight) * 100.0, 2)
                : 0.0;
            $suggested = $dailyBudget !== null && $dailyBudget > 0 && $allowed
                ? round($dailyBudget * ($share / 100.0), 2)
                : null;

            $constraints = is_array($item->audience_constraints)
                ? $item->audience_constraints
                : [];
            if (is_array($constraints['ad_director'] ?? null)) {
                $constraints['ad_director']['final_budget_share_percent'] = $share;
                $constraints['ad_director']['suggested_daily_budget'] = $suggested;
            }

            $item->forceFill([
                'budget_share_percent' => $share,
                'suggested_daily_budget' => $suggested,
                'audience_constraints' => $constraints,
            ])->save();
        }
    }

    /** @param array<string,int> $counts */
    private function planDecision(array $counts): string
    {
        if (($counts['run'] ?? 0) > 0) {
            return 'run';
        }
        if (($counts['test'] ?? 0) > 0) {
            return 'test';
        }
        if (($counts['research'] ?? 0) > 0) {
            return 'research';
        }
        if (($counts['hold'] ?? 0) > 0) {
            return 'hold';
        }

        return 'block';
    }

    private function hypothesisScore(string $productKey, array $memory): float
    {
        $rows = collect((array) ($memory['hypotheses'] ?? []))
            ->filter(static fn ($row): bool => is_array($row))
            ->filter(static fn (array $row): bool =>
                ! filled($row['product_key'] ?? null)
                || (string) $row['product_key'] === $productKey
            );

        if ($rows->isEmpty()) {
            return 50.0;
        }

        return round((float) $rows->avg(static function (array $row): float {
            return match ((string) ($row['status'] ?? 'untested')) {
                'supported' => 85.0,
                'rejected' => 25.0,
                'testing' => 58.0,
                default => 45.0,
            };
        }), 2);
    }

    private function score(mixed $value, float $fallback): float
    {
        if (! is_numeric($value)) {
            return $fallback;
        }

        return max(0.0, min(100.0, (float) $value));
    }

    /** @return array<string,mixed> */
    private function emptyResult(string $reason): array
    {
        return [
            'agent' => 'ad_director',
            'decision' => 'block',
            'director_score' => 0.0,
            'items' => [],
            'priority_order' => [],
            'decision_counts' => ['block' => 1],
            'reason' => $reason,
        ];
    }
}
