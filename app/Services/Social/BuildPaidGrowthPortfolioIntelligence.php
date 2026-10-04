<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\PaidGrowthHypothesis;
use App\Models\PaidGrowthPlan;
use App\Models\PaidGrowthPlanItem;
use App\Models\Tenant;
use Illuminate\Support\Collection;

final class BuildPaidGrowthPortfolioIntelligence
{
    /** @return array<string,mixed> */
    public function apply(
        Tenant $tenant,
        PaidGrowthPlan $plan,
        array $learning,
        ?float $dailyBudget,
        ?string $currency,
    ): array {
        $plan->loadMissing('items');
        $items = $plan->items;
        if ($items->isEmpty()) {
            return $this->emptyResult();
        }

        $history = collect((array) ($learning['prediction_vs_actual'] ?? []))
            ->filter(static fn ($row): bool => is_array($row));
        $hypotheses = PaidGrowthHypothesis::query()
            ->where('tenant_id', $tenant->id)
            ->get();

        $attributedOrders = (int) ($learning['attributed_orders'] ?? 0);
        $attributedExecutions = (int) ($learning['attributed_order_executions'] ?? 0);
        $profitReadyExecutions = (int) data_get(
            $learning,
            'profit_readiness.ready_executions',
            0,
        );

        $mode = match (true) {
            $profitReadyExecutions >= 2 && $attributedOrders >= 3 => 'profit_optimized',
            $attributedExecutions >= 2 && $attributedOrders >= 2 => 'commercial_exploitation',
            default => 'learning_only',
        };
        $targetExploitShare = match ($mode) {
            'profit_optimized' => 75.0,
            'commercial_exploitation' => 60.0,
            default => 0.0,
        };

        $insights = $items->mapWithKeys(function (PaidGrowthPlanItem $item) use (
            $history,
            $hypotheses,
            $mode,
            $currency,
        ): array {
            $productRows = $history->filter(static fn (array $row): bool =>
                (string) ($row['product_key'] ?? '') !== ''
                && (string) ($row['product_key'] ?? '') === (string) $item->product_key
            );
            $sameCurrencyRows = $this->sameCurrencyRows($productRows, $currency);

            $measuredExecutions = $productRows->count();
            $orderExecutions = $productRows->filter(static fn (array $row): bool =>
                (int) ($row['attributed_order_count'] ?? 0) > 0
            )->count();
            $orders = (int) $productRows->sum(
                static fn (array $row): int => (int) ($row['attributed_order_count'] ?? 0),
            );
            $spend = round((float) $sameCurrencyRows->sum(
                static fn (array $row): float => is_numeric($row['spend'] ?? null)
                    ? (float) $row['spend']
                    : 0.0,
            ), 2);
            $reliableRevenue = round((float) $sameCurrencyRows->sum(
                static fn (array $row): float => is_numeric($row['reliable_attributed_revenue'] ?? null)
                    ? (float) $row['reliable_attributed_revenue']
                    : 0.0,
            ), 2);
            $profitRows = $sameCurrencyRows->filter(static fn (array $row): bool =>
                ($row['profit_ready'] ?? false) === true
                && is_numeric($row['estimated_contribution_after_ad_spend'] ?? null)
                && is_numeric($row['verified_gross_margin_percent'] ?? null)
            );
            $contribution = round((float) $profitRows->sum(
                static fn (array $row): float =>
                    (float) $row['estimated_contribution_after_ad_spend'],
            ), 2);
            $marginValues = $profitRows
                ->pluck('verified_gross_margin_percent')
                ->filter(static fn ($value): bool => is_numeric($value));
            $verifiedMargin = $marginValues->isNotEmpty()
                ? round((float) $marginValues->avg(), 2)
                : null;

            $observedRoas = $spend > 0 && $reliableRevenue > 0
                ? round($reliableRevenue / $spend, 4)
                : null;
            $observedContributionPerAdSpend = $spend > 0 && $profitRows->count() >= 2
                ? round($contribution / $spend, 4)
                : null;
            $smoothedOrderSignalProbability = $measuredExecutions > 0
                ? round((($orderExecutions + 1) / ($measuredExecutions + 2)) * 100, 2)
                : null;

            $decisionScore = $this->score(
                data_get(
                    $item->audience_constraints,
                    'decision_quality.prelaunch_simulation.overall_score',
                ),
                50.0,
            );
            $criticVerdict = (string) data_get(
                $item->audience_constraints,
                'counterfactual_critic.verdict',
                'unreviewed',
            );
            $criticChallengeScore = $this->score(
                data_get(
                    $item->audience_constraints,
                    'counterfactual_critic.challenge_score',
                ),
                $criticVerdict === 'unreviewed' ? 65.0 : 50.0,
            );
            $criticPenalty = match ($criticVerdict) {
                'block' => 35.0,
                'research_first' => 24.0,
                'approve_with_test' => 8.0,
                'approve' => 0.0,
                default => 15.0,
            };
            $hypothesis = $this->hypothesisAlignment($item, $hypotheses);
            $historicalScore = $this->historicalCommercialScore(
                $measuredExecutions,
                $orders,
                $observedRoas,
                $observedContributionPerAdSpend,
            );
            $expectedValueScore = round(max(0.0, min(
                100.0,
                ($decisionScore * 0.35)
                + ((float) $item->priority_score * 0.20)
                + ((float) $item->confidence * 0.10)
                + ($historicalScore * 0.25)
                + ($hypothesis['score'] * 0.10)
                - $criticPenalty,
            )), 2);

            $profitEvidenceReady = $profitRows->count() >= 2 && $orders >= 2;
            $commercialEvidenceReady = $measuredExecutions >= 2 && $orders >= 1;
            $criticAllowsExploit = $criticVerdict === 'approve';
            $exploitEligible = $criticAllowsExploit && match ($mode) {
                'profit_optimized' => $profitEvidenceReady,
                'commercial_exploitation' => $commercialEvidenceReady,
                default => false,
            };
            $uncertaintyScore = min(
                100.0,
                $this->uncertaintyScore(
                    $measuredExecutions,
                    $orders,
                    $hypothesis,
                ) + ($criticChallengeScore * 0.20),
            );
            $exploreWeight = max(
                1.0,
                ($decisionScore * 0.35)
                + ((float) $item->priority_score * 0.25)
                + ($uncertaintyScore * 0.40),
            );
            $exploitWeight = $exploitEligible
                ? max(1.0, $expectedValueScore)
                : 0.0;

            return [$item->id => [
                'item_id' => $item->id,
                'product_key' => $item->product_key,
                'product_name' => $item->product_name,
                'mode' => $mode,
                'measured_executions' => $measuredExecutions,
                'order_executions' => $orderExecutions,
                'attributed_orders' => $orders,
                'same_currency_spend' => $spend,
                'reliable_attributed_revenue' => $reliableRevenue,
                'observed_roas' => $observedRoas,
                'verified_gross_margin_percent' => $verifiedMargin,
                'observed_contribution_after_ad_spend' => $profitRows->isNotEmpty()
                    ? $contribution
                    : null,
                'observed_contribution_per_ad_spend' => $observedContributionPerAdSpend,
                'smoothed_order_signal_probability_percent' => $smoothedOrderSignalProbability,
                'profit_ready' => $profitEvidenceReady,
                'commercial_evidence_ready' => $commercialEvidenceReady,
                'expected_value_score' => $expectedValueScore,
                'historical_commercial_score' => $historicalScore,
                'uncertainty_score' => $uncertaintyScore,
                'hypothesis_alignment' => $hypothesis,
                'counterfactual_critic_verdict' => $criticVerdict,
                'counterfactual_critic_challenge_score' => round($criticChallengeScore, 2),
                'counterfactual_critic_allows_exploit' => $criticAllowsExploit,
                'exploit_eligible' => $exploitEligible,
                'exploit_weight' => $exploitWeight,
                'explore_weight' => $exploreWeight,
                'currency' => $currency,
            ]];
        });

        $effectiveMode = $mode;
        $exploitCandidates = $insights
            ->filter(static fn (array $row): bool => $row['exploit_eligible'] === true);
        $exploreCandidates = $insights
            ->reject(static fn (array $row): bool => $row['exploit_eligible'] === true);

        if ($targetExploitShare > 0 && $exploitCandidates->isEmpty()) {
            $effectiveMode = 'learning_only';
            $targetExploitShare = 0.0;
            $exploreCandidates = $insights;
        }

        if ($targetExploitShare > 0
            && $items->count() > 1
            && $exploreCandidates->isEmpty()) {
            $exploreId = $insights
                ->sortByDesc('uncertainty_score')
                ->keys()
                ->first();
            if ($exploreId !== null) {
                $exploreCandidates = collect([$exploreId => $insights[$exploreId]]);
                $exploitCandidates = $exploitCandidates->except([$exploreId]);
            }
        }

        if ($targetExploitShare > 0 && $exploitCandidates->isEmpty()) {
            $effectiveMode = 'learning_only';
            $targetExploitShare = 0.0;
            $exploreCandidates = $insights;
        }

        $targetExploreShare = 100.0 - $targetExploitShare;
        $shares = collect($items->pluck('id')->mapWithKeys(
            static fn ($id): array => [(int) $id => 0.0],
        ));
        $exploitAllocation = $this->allocatePool(
            $exploitCandidates,
            'exploit_weight',
            $targetExploitShare,
        );
        $exploreAllocation = $this->allocatePool(
            $exploreCandidates->isNotEmpty() ? $exploreCandidates : $insights,
            'explore_weight',
            $targetExploreShare,
        );
        foreach ($shares->keys() as $id) {
            $shares[$id] = round(
                (float) ($exploitAllocation[$id] ?? 0.0)
                + (float) ($exploreAllocation[$id] ?? 0.0),
                2,
            );
        }
        $this->normalizeShares($shares, $insights);

        $budgets = collect();
        if ($dailyBudget !== null) {
            foreach ($shares as $id => $share) {
                $budgets[$id] = round($dailyBudget * ((float) $share / 100.0), 2);
            }
            $this->normalizeBudget($budgets, $dailyBudget, $shares);
        }

        $roleCounts = ['exploit' => 0, 'explore' => 0, 'validate' => 0];
        foreach ($items as $item) {
            $insight = $insights[$item->id];
            $exploitShare = (float) ($exploitAllocation[$item->id] ?? 0.0);
            $exploreShare = (float) ($exploreAllocation[$item->id] ?? 0.0);
            $role = $exploitShare > 0
                ? 'exploit'
                : ($insight['measured_executions'] === 0 ? 'explore' : 'validate');
            $roleCounts[$role]++;

            $itemBudget = $dailyBudget !== null
                ? (float) ($budgets[$item->id] ?? 0.0)
                : null;
            $expectedContribution = null;
            if ($itemBudget !== null
                && $insight['profit_ready'] === true
                && $insight['measured_executions'] >= 3
                && $insight['attributed_orders'] >= 3
                && is_numeric($insight['observed_contribution_per_ad_spend'])) {
                $expectedContribution = round(
                    $itemBudget * (float) $insight['observed_contribution_per_ad_spend'],
                    2,
                );
            }

            $portfolioRow = [
                ...$insight,
                'role' => $role,
                'final_budget_share_percent' => (float) ($shares[$item->id] ?? 0.0),
                'exploit_component_percent' => round($exploitShare, 2),
                'explore_component_percent' => round($exploreShare, 2),
                'suggested_daily_budget' => $itemBudget,
                'expected_daily_contribution_after_ad_spend' => $expectedContribution,
                'expected_contribution_ready' => $expectedContribution !== null,
                'expectation_caveat' => $expectedContribution !== null
                    ? 'Historical contribution efficiency extrapolated to the proposed daily budget. This is not a guaranteed profit forecast.'
                    : 'No currency profit forecast is allowed until enough directly attributed orders and verified margin evidence exist.',
                'allocation_reason' => $this->allocationReason($role, $insight, $effectiveMode),
            ];

            $constraints = is_array($item->audience_constraints)
                ? $item->audience_constraints
                : [];
            $constraints['portfolio_intelligence'] = $portfolioRow;
            $item->forceFill([
                'audience_constraints' => $constraints,
                'budget_share_percent' => (float) ($shares[$item->id] ?? 0.0),
                'suggested_daily_budget' => $itemBudget,
            ])->save();
        }

        $summary = [
            'mode' => $effectiveMode,
            'profit_optimization_ready' => $effectiveMode === 'profit_optimized',
            'commercial_exploitation_ready' => in_array(
                $effectiveMode,
                ['profit_optimized', 'commercial_exploitation'],
                true,
            ),
            'target_exploitation_share_percent' => round($targetExploitShare, 2),
            'target_exploration_share_percent' => round($targetExploreShare, 2),
            'actual_exploitation_share_percent' => round((float) $exploitAllocation->sum(), 2),
            'actual_exploration_share_percent' => round((float) $exploreAllocation->sum(), 2),
            'role_counts' => $roleCounts,
            'daily_budget_guardrail' => $dailyBudget,
            'currency' => $currency,
            'items' => $items->count(),
            'direct_attributed_orders' => $attributedOrders,
            'direct_attributed_order_executions' => $attributedExecutions,
            'profit_ready_executions' => $profitReadyExecutions,
            'rules' => [
                'owner_budget_guardrail_never_exceeded' => true,
                'no_numeric_budget_without_owner_guardrail' => true,
                'profit_claim_requires_verified_margin' => true,
                'profit_exploitation_requires_direct_attribution' => true,
                'exploration_reserved_when_multiple_candidates_exist' => true,
                'expected_contribution_is_historical_extrapolation_not_guarantee' => true,
                'counterfactual_critic_required_for_exploitation' => true,
                'approve_with_test_is_not_exploit_ready' => true,
            ],
        ];

        $rules = is_array($plan->rules) ? $plan->rules : [];
        $rules['portfolio_intelligence'] = $summary;
        $plan->forceFill(['rules' => $rules])->save();
        $plan->unsetRelation('items');

        return $summary;
    }

    /** @return Collection<int,array<string,mixed>> */
    private function sameCurrencyRows(Collection $rows, ?string $currency): Collection
    {
        if (! filled($currency)) {
            return collect();
        }

        $currency = strtoupper((string) $currency);
        return $rows->filter(static fn (array $row): bool =>
            strtoupper((string) ($row['currency'] ?? '')) === $currency
        );
    }

    /** @return array{score:float,status:string|null,field_key:string|null,probability_percent:float|null,evidence_count:int} */
    private function hypothesisAlignment(
        PaidGrowthPlanItem $item,
        Collection $hypotheses,
    ): array {
        $fields = collect((array) data_get(
            $item->audience_constraints,
            'meta_field_recommendations',
            [],
        ))->filter(static fn ($row): bool => is_array($row));

        $matches = $hypotheses->filter(function (PaidGrowthHypothesis $hypothesis) use ($item, $fields): bool {
            if ($hypothesis->product_key !== null
                && (string) $hypothesis->product_key !== (string) $item->product_key) {
                return false;
            }
            $value = trim((string) data_get($fields, $hypothesis->field_key.'.value', ''));
            return $value !== '';
        });

        if ($matches->isEmpty()) {
            return [
                'score' => 50.0,
                'status' => null,
                'field_key' => null,
                'probability_percent' => null,
                'evidence_count' => 0,
            ];
        }

        $best = null;
        $bestScore = 50.0;
        foreach ($matches as $hypothesis) {
            $value = trim((string) data_get($fields, $hypothesis->field_key.'.value', ''));
            $isControl = $this->sameText($value, $hypothesis->control_value);
            $isChallenger = $this->sameText($value, $hypothesis->challenger_value);
            if (! $isControl && ! $isChallenger) {
                continue;
            }

            $score = 50.0;
            if ($hypothesis->status === 'supported') {
                $score += $isChallenger ? 28.0 : -12.0;
            } elseif ($hypothesis->status === 'rejected') {
                $score += $isControl ? 18.0 : -28.0;
            } elseif ($hypothesis->status === 'testing') {
                $score += 2.0;
            }
            $score += min(10.0, ((int) $hypothesis->evidence_count) * 0.8);
            $score = max(0.0, min(100.0, $score));

            if ($best === null || abs($score - 50.0) > abs($bestScore - 50.0)) {
                $best = $hypothesis;
                $bestScore = $score;
            }
        }

        if (! $best) {
            return [
                'score' => 50.0,
                'status' => null,
                'field_key' => null,
                'probability_percent' => null,
                'evidence_count' => 0,
            ];
        }

        return [
            'score' => round($bestScore, 2),
            'status' => $best->status,
            'field_key' => $best->field_key,
            'probability_percent' => round(
                (float) $best->probability_challenger_better * 100,
                2,
            ),
            'evidence_count' => (int) $best->evidence_count,
        ];
    }

    private function historicalCommercialScore(
        int $executions,
        int $orders,
        ?float $roas,
        ?float $contributionPerSpend,
    ): float {
        if ($executions === 0) {
            return 35.0;
        }

        $score = 30.0;
        $score += min(25.0, $orders * 5.0);
        if ($roas !== null) {
            $score += min(20.0, max(0.0, $roas) * 4.0);
        }
        if ($contributionPerSpend !== null) {
            $score += min(20.0, max(-10.0, $contributionPerSpend * 10.0));
        }
        if ($executions >= 5) {
            $score += 5.0;
        }

        return round(max(0.0, min(100.0, $score)), 2);
    }

    /** @param array<string,mixed> $hypothesis */
    private function uncertaintyScore(
        int $executions,
        int $orders,
        array $hypothesis,
    ): float {
        $score = match (true) {
            $executions === 0 => 95.0,
            $executions === 1 => 82.0,
            $executions <= 3 => 68.0,
            $executions <= 5 => 52.0,
            default => 35.0,
        };
        if ($orders === 0) {
            $score += 5.0;
        }
        if (in_array($hypothesis['status'] ?? null, ['untested', 'testing'], true)) {
            $score += 8.0;
        }
        if (in_array($hypothesis['status'] ?? null, ['supported', 'rejected'], true)
            && (int) ($hypothesis['evidence_count'] ?? 0) >= 8) {
            $score -= 15.0;
        }

        return round(max(0.0, min(100.0, $score)), 2);
    }

    /** @return Collection<int,float> */
    private function allocatePool(
        Collection $candidates,
        string $weightKey,
        float $poolShare,
    ): Collection {
        if ($poolShare <= 0 || $candidates->isEmpty()) {
            return collect();
        }

        $weights = $candidates->mapWithKeys(static fn (array $row): array => [
            (int) $row['item_id'] => max(1.0, (float) ($row[$weightKey] ?? 1.0)),
        ]);
        $total = (float) $weights->sum();
        if ($total <= 0) {
            return collect();
        }

        return $weights->map(static fn (float $weight): float =>
            round(($weight / $total) * $poolShare, 2)
        );
    }

    private function normalizeShares(Collection $shares, Collection $insights): void
    {
        $delta = round(100.0 - (float) $shares->sum(), 2);
        if (abs($delta) < 0.001) {
            return;
        }
        $topId = $insights->sortByDesc('expected_value_score')->keys()->first();
        if ($topId !== null) {
            $shares[$topId] = round((float) ($shares[$topId] ?? 0.0) + $delta, 2);
        }
    }

    private function normalizeBudget(
        Collection $budgets,
        float $dailyBudget,
        Collection $shares,
    ): void {
        $delta = round($dailyBudget - (float) $budgets->sum(), 2);
        if (abs($delta) < 0.001) {
            return;
        }
        $topId = $shares->sortDesc()->keys()->first();
        if ($topId !== null) {
            $budgets[$topId] = round((float) ($budgets[$topId] ?? 0.0) + $delta, 2);
        }
    }

    /** @param array<string,mixed> $insight */
    private function allocationReason(string $role, array $insight, string $mode): string
    {
        $criticVerdict = (string) ($insight['counterfactual_critic_verdict'] ?? 'unreviewed');
        if (in_array($criticVerdict, ['block', 'research_first'], true)) {
            return 'Counterfactual Critic prevents exploitation until the identified contradictions/blockers are resolved; allocation remains learning/validation only.';
        }
        if ($criticVerdict === 'approve_with_test') {
            return 'Counterfactual Critic allows only a controlled test; this item is not eligible for exploitation until the challenged assumption is validated.';
        }
        if ($criticVerdict === 'unreviewed') {
            return 'No Counterfactual Critic review exists for this legacy item, so it is kept out of exploitation until reviewed.';
        }

        if ($role === 'exploit') {
            return $mode === 'profit_optimized'
                ? 'Allocated from the exploitation pool because this product has directly attributed orders plus verified margin-based contribution evidence.'
                : 'Allocated from the exploitation pool because this product has repeated directly attributed commercial results. Profit optimization is not claimed without verified margin evidence.';
        }

        if ($role === 'validate') {
            return 'Allocated for validation because some first-party evidence exists but it is not strong enough for exploitation.';
        }

        return 'Allocated for exploration because evidence is limited or uncertainty remains high; this is a learning allocation, not a claim that the option is already profitable.';
    }

    private function score(mixed $value, float $fallback): float
    {
        if (! is_numeric($value)) {
            return $fallback;
        }
        return max(0.0, min(100.0, (float) $value));
    }

    private function sameText(string $left, string $right): bool
    {
        return mb_strtolower(trim($left)) === mb_strtolower(trim($right));
    }

    /** @return array<string,mixed> */
    private function emptyResult(): array
    {
        return [
            'mode' => 'learning_only',
            'profit_optimization_ready' => false,
            'commercial_exploitation_ready' => false,
            'target_exploitation_share_percent' => 0.0,
            'target_exploration_share_percent' => 100.0,
            'actual_exploitation_share_percent' => 0.0,
            'actual_exploration_share_percent' => 100.0,
            'role_counts' => ['exploit' => 0, 'explore' => 0, 'validate' => 0],
            'items' => 0,
            'rules' => [
                'profit_claim_requires_verified_margin' => true,
                'owner_budget_guardrail_never_exceeded' => true,
            ],
        ];
    }
}
