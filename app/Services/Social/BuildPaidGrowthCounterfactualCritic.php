<?php
declare(strict_types=1);

namespace App\Services\Social;

use Illuminate\Support\Collection;

final class BuildPaidGrowthCounterfactualCritic
{
    /**
     * @param array<string,mixed> $context
     * @return array<string,mixed>
     */
    public function review(array $context): array
    {
        $metaFields = collect(is_array($context['meta_fields'] ?? null)
            ? $context['meta_fields']
            : [])->filter(static fn ($row): bool => is_array($row));
        $decision = is_array($context['decision_quality'] ?? null)
            ? $context['decision_quality']
            : [];
        $council = is_array($context['specialist_council'] ?? null)
            ? $context['specialist_council']
            : [];
        $learning = is_array($context['paid_growth_learning'] ?? null)
            ? $context['paid_growth_learning']
            : [];
        $hypothesisMemory = is_array($context['hypothesis_memory'] ?? null)
            ? $context['hypothesis_memory']
            : [];
        $conversation = is_array($context['conversation_commerce'] ?? null)
            ? $context['conversation_commerce']
            : [];
        $productAudience = is_array($context['product_audience'] ?? null)
            ? $context['product_audience']
            : [];
        $competitor = is_array($context['competitor_intelligence'] ?? null)
            ? $context['competitor_intelligence']
            : [];
        $occasion = is_array($context['occasion_intelligence'] ?? null)
            ? $context['occasion_intelligence']
            : [];
        $creative = is_array($context['creative_audience_intelligence'] ?? null)
            ? $context['creative_audience_intelligence']
            : [];

        $risks = collect();
        $requiredActions = collect();
        $causalWarnings = collect();
        $cheaperTests = collect();

        $researchGaps = collect((array) ($decision['research_gaps'] ?? []))
            ->filter(static fn ($row): bool => is_array($row));
        $contradictions = collect((array) ($decision['evidence_contradictions'] ?? []))
            ->filter(static fn ($row): bool => is_array($row));
        $prelaunchScore = $this->score(data_get(
            $decision,
            'prelaunch_simulation.overall_score',
        ), 50.0);

        foreach ($researchGaps as $gap) {
            $level = (string) ($gap['level'] ?? 'hypothesis');
            $this->pushRisk(
                $risks,
                'research_gap_'.(string) ($gap['field_key'] ?? 'unknown'),
                $level === 'blocked' ? 'high' : 'medium',
                'Evidence gap: '.trim((string) ($gap['reason'] ?? 'Important evidence is missing.')),
                [(string) ($gap['field_key'] ?? 'unknown')],
            );
        }

        foreach ($contradictions as $row) {
            $this->pushRisk(
                $risks,
                'contradiction_'.(string) ($row['field_key'] ?? 'unknown'),
                in_array((string) ($row['strength'] ?? ''), ['high', 'strong_external'], true)
                    ? 'high'
                    : 'medium',
                'Selected value conflicts with other evidence: '.(string) ($row['selected_value'] ?? '')
                    .' vs '.(string) ($row['other_value'] ?? '').'.',
                [(string) ($row['type'] ?? 'evidence_conflict')],
            );
        }

        $blockedFields = $metaFields->filter(static fn (array $field): bool =>
            (string) ($field['verification_level'] ?? '') === 'blocked'
        );
        foreach ($blockedFields as $key => $field) {
            $this->pushRisk(
                $risks,
                'blocked_field_'.(string) $key,
                'high',
                'Meta field "'.str_replace('_', ' ', (string) $key).'" is blocked: '
                    .trim((string) ($field['caveat'] ?? 'required evidence/capability is missing.')),
                ['blocked_meta_field'],
            );
            $requiredActions->push('Resolve blocked field: '.str_replace('_', ' ', (string) $key).'.');
        }

        if (($context['readiness'] ?? null) === 'waiting_for_asset'
            || ($creative['ready'] ?? false) !== true) {
            $this->pushRisk(
                $risks,
                'creative_not_ready',
                ($context['readiness'] ?? null) === 'waiting_for_asset' ? 'high' : 'medium',
                (string) ($creative['reason'] ?? 'No sufficiently matched real creative is ready for this recommendation.'),
                ['real_media_analysis'],
            );
            $requiredActions->push('Provide or select a real Muse asset that matches the product, occasion and ad format.');
        }

        if (($productAudience['ready'] ?? false) !== true) {
            $this->pushRisk(
                $risks,
                'product_audience_not_ready',
                'medium',
                (string) ($productAudience['reason'] ?? 'Product-specific audience evidence is not strong enough.'),
                ['product_audience_matrix'],
            );
        }

        if (($council['disagreement_detected'] ?? false) === true) {
            $this->pushRisk(
                $risks,
                'specialist_disagreement',
                'medium',
                'Specialists materially disagree; score spread is '.round((float) ($council['score_spread'] ?? 0), 1).'.',
                ['specialist_council'],
            );
        }

        $measuredExecutions = (int) ($learning['measured_executions'] ?? 0);
        $attributedOrders = (int) ($learning['attributed_orders'] ?? 0);
        if (($learning['ready'] ?? false) !== true) {
            $this->pushRisk(
                $risks,
                'first_party_learning_not_ready',
                'medium',
                'Muse does not yet have enough measured paid-ad evidence for reliable first-party learning.',
                ['paid_growth_learning'],
            );
        }

        if ($attributedOrders > 0) {
            $causalWarnings->push([
                'key' => 'attribution_is_not_incrementality',
                'severity' => 'medium',
                'warning' => 'An attributed order does not prove the ad caused the order; the customer may have purchased anyway.',
                'resolution' => 'Use a controlled/holdout comparison before claiming incremental lift.',
            ]);
        }
        if ($measuredExecutions > 0 && ! empty($learning['reliable_field_patterns'])) {
            $causalWarnings->push([
                'key' => 'observational_pattern_is_not_causal',
                'severity' => 'medium',
                'warning' => 'Historical field performance is observational. Multiple fields may have changed together.',
                'resolution' => 'Confirm the field with a one-variable control/challenger experiment.',
            ]);
        }
        if (($competitor['ready'] ?? false) === true) {
            $causalWarnings->push([
                'key' => 'competitor_repetition_is_not_profit',
                'severity' => 'low',
                'warning' => 'A competitor repeating a format, hook or offer does not prove it is profitable.',
                'resolution' => 'Treat competitor repetition as a test signal only.',
            ]);
        }
        if (($occasion['ready'] ?? false) === true) {
            $causalWarnings->push([
                'key' => 'seasonality_is_not_incremental_lift',
                'severity' => 'low',
                'warning' => 'Demand rising around an occasion does not prove the ad creates incremental demand.',
                'resolution' => 'Compare against a control/time baseline when enough volume exists.',
            ]);
        }

        $hypothesisCritique = $this->hypothesisCritique(
            $metaFields,
            $hypothesisMemory,
            (string) ($context['product_key'] ?? ''),
        );
        foreach ($hypothesisCritique['risks'] as $risk) {
            $risks->push($risk);
        }
        foreach ($hypothesisCritique['actions'] as $action) {
            $requiredActions->push($action);
        }

        $topLostSale = collect((array) ($conversation['lost_sale_reasons'] ?? []))
            ->filter(static fn ($row): bool => is_array($row))
            ->sortByDesc(static fn (array $row): float => (float) ($row['share_percent'] ?? 0))
            ->first();
        if (($conversation['ready'] ?? false) === true
            && is_array($topLostSale)
            && (float) ($topLostSale['share_percent'] ?? 0) >= 25
            && in_array((string) ($topLostSale['evidence_level'] ?? ''), ['directional', 'strong_internal_signal'], true)) {
            $reason = str_replace('_', ' ', (string) ($topLostSale['reason'] ?? 'unknown'));
            $this->pushRisk(
                $risks,
                'funnel_loss_'.$reason,
                (float) ($topLostSale['share_percent'] ?? 0) >= 40 ? 'high' : 'medium',
                'A material share of recent lost/stalled conversations is linked to "'.$reason.'" (≈'
                    .round((float) ($topLostSale['share_percent'] ?? 0)).'%). Scaling ads may amplify this funnel leak.',
                ['aggregate_conversation_commerce'],
            );
            $requiredActions->push('Address or explicitly test the "'.$reason.'" funnel blocker before aggressive scaling.');
        }

        $nextExperiment = is_array($council['recommended_next_experiment'] ?? null)
            ? $council['recommended_next_experiment']
            : data_get($decision, 'recommended_next_experiment');
        if (is_array($nextExperiment)) {
            $cheaperTests->push([
                'type' => 'single_variable_test',
                'field_key' => (string) ($nextExperiment['field_key'] ?? 'unknown'),
                'control' => (string) ($nextExperiment['control_value'] ?? $nextExperiment['current_value'] ?? ''),
                'challenger' => (string) ($nextExperiment['challenger'] ?? ''),
                'why_cheaper' => 'Reuses the current product/creative and changes one field only, reducing the amount of new evidence needed.',
                'decision_rule' => (string) ($nextExperiment['decision_rule']
                    ?? 'Prefer attributed orders/revenue over CTR; keep the result provisional if commercial events are sparse.'),
            ]);
        }

        $challengerTests = collect((array) data_get(
            $decision,
            'prelaunch_simulation.challenger_tests',
            [],
        ))->filter(static fn ($row): bool => is_array($row));
        foreach ($challengerTests->take(2) as $row) {
            $cheaperTests->push([
                'type' => 'field_challenger',
                'field_key' => (string) ($row['field_key'] ?? 'unknown'),
                'control' => (string) ($row['current_value'] ?? ''),
                'challenger' => (string) ($row['challenger'] ?? ''),
                'why_cheaper' => 'Tests the unresolved assumption without rebuilding the whole campaign.',
                'decision_rule' => 'Hold the remaining fields stable and judge primarily on qualified commercial outcomes.',
            ]);
        }

        if (($creative['ready'] ?? false) === true
            && is_array($creative['ranked_assets'] ?? null)
            && count($creative['ranked_assets']) >= 2) {
            $assets = array_values($creative['ranked_assets']);
            $cheaperTests->push([
                'type' => 'creative_asset_test',
                'field_key' => 'creative_asset',
                'control' => 'asset #'.(string) ($assets[0]['asset_id'] ?? ''),
                'challenger' => 'asset #'.(string) ($assets[1]['asset_id'] ?? ''),
                'why_cheaper' => 'Uses two existing real Muse assets instead of generating new creative.',
                'decision_rule' => 'Keep audience, offer and budget logic stable; prefer qualified DMs/orders over CTR.',
            ]);
        }

        $highRisks = $risks->where('severity', 'high')->count();
        $mediumRisks = $risks->where('severity', 'medium')->count();
        $contradictionCount = $contradictions->count();
        $challengeScore = round(min(
            100.0,
            max(0.0,
                ((100.0 - $prelaunchScore) * 0.35)
                + min(30.0, $highRisks * 15.0)
                + min(20.0, $mediumRisks * 5.0)
                + min(18.0, $contradictionCount * 9.0)
                + (($council['disagreement_detected'] ?? false) ? 8.0 : 0.0)
                + (($learning['ready'] ?? false) === true ? 0.0 : 6.0)
            ),
        ), 2);

        $hardBlock = ($context['readiness'] ?? null) === 'waiting_for_asset'
            || $blockedFields->isNotEmpty()
            || $hypothesisCritique['hard_block'] === true;
        $verdict = match (true) {
            $hardBlock => 'block',
            $challengeScore >= 68 || $highRisks >= 2 || $contradictionCount >= 2 => 'research_first',
            $challengeScore >= 28
                || $mediumRisks > 0
                || is_array($nextExperiment) => 'approve_with_test',
            default => 'approve',
        };

        if ($verdict === 'block') {
            $requiredActions->prepend('Do not approve this recommendation for execution until the blocking issue is resolved.');
        } elseif ($verdict === 'research_first') {
            $requiredActions->prepend('Collect the missing/contradictory evidence before allocating meaningful spend.');
        } elseif ($verdict === 'approve_with_test') {
            $requiredActions->prepend('Approve only as a controlled test; do not treat the recommendation as proven.');
        }

        $risks = $risks
            ->unique('key')
            ->sortBy(static fn (array $risk): int => match ($risk['severity'] ?? 'low') {
                'high' => 0,
                'medium' => 1,
                default => 2,
            })
            ->values();

        return [
            'agent' => 'counterfactual_critic',
            'verdict' => $verdict,
            'challenge_score' => $challengeScore,
            'prelaunch_score_reviewed' => round($prelaunchScore, 2),
            'strongest_case_against' => $risks->first()['reason'] ?? 'No material counter-evidence was found in the currently available evidence.',
            'strongest_case_for' => $this->strongestCaseFor(
                $prelaunchScore,
                $productAudience,
                $creative,
                $learning,
            ),
            'plan_can_be_wrong_because' => $risks->take(10)->all(),
            'contradicting_evidence' => $contradictions->take(10)->values()->all(),
            'correlation_causation_checks' => $causalWarnings->unique('key')->values()->take(8)->all(),
            'cheaper_alternative_tests' => $cheaperTests
                ->filter(static fn (array $row): bool => filled($row['challenger'] ?? null))
                ->unique(static fn (array $row): string => (string) ($row['type'] ?? '').'|'.(string) ($row['field_key'] ?? ''))
                ->values()
                ->take(4)
                ->all(),
            'required_actions' => $requiredActions->filter()->unique()->values()->take(10)->all(),
            'evidence_balance' => [
                'support_score' => round($prelaunchScore, 2),
                'high_risks' => $highRisks,
                'medium_risks' => $mediumRisks,
                'contradictions' => $contradictionCount,
                'causal_warnings' => $causalWarnings->count(),
                'measured_executions' => $measuredExecutions,
                'attributed_orders' => $attributedOrders,
            ],
            'questions_asked' => [
                'Why could this recommendation be wrong?',
                'What evidence contradicts it?',
                'Are we confusing correlation with causation?',
                'What cheaper controlled test can answer the uncertainty?',
            ],
            'rules' => [
                'adversarial_review' => true,
                'no_extra_llm_call' => true,
                'raw_dm_text_not_used' => true,
                'customer_identity_not_used' => true,
                'attribution_is_not_incrementality' => true,
                'competitor_repetition_is_not_profitability' => true,
                'human_approval_still_required' => true,
            ],
        ];
    }

    /** @return array{risks:list<array<string,mixed>>,actions:list<string>,hard_block:bool} */
    private function hypothesisCritique(
        Collection $metaFields,
        array $memory,
        string $productKey,
    ): array {
        $risks = [];
        $actions = [];
        $hardBlock = false;

        foreach ((array) ($memory['hypotheses'] ?? []) as $hypothesis) {
            if (! is_array($hypothesis)) {
                continue;
            }
            if ($productKey !== ''
                && filled($hypothesis['product_key'] ?? null)
                && (string) $hypothesis['product_key'] !== $productKey) {
                continue;
            }

            $fieldKey = (string) ($hypothesis['field_key'] ?? '');
            $selected = trim((string) data_get($metaFields, $fieldKey.'.value', ''));
            if ($fieldKey === '' || $selected === '') {
                continue;
            }

            $control = trim((string) ($hypothesis['control_value'] ?? ''));
            $challenger = trim((string) ($hypothesis['challenger_value'] ?? ''));
            $status = (string) ($hypothesis['status'] ?? 'untested');
            $probability = (float) ($hypothesis['probability_percent'] ?? 50);
            $selectedIsControl = $this->sameText($selected, $control);
            $selectedIsChallenger = $this->sameText($selected, $challenger);
            if (! $selectedIsControl && ! $selectedIsChallenger) {
                continue;
            }

            if ($status === 'supported' && $selectedIsControl) {
                $risks[] = [
                    'key' => 'supported_hypothesis_conflict_'.$fieldKey,
                    'severity' => 'high',
                    'reason' => 'The selected '.$fieldKey.' uses the control value even though the challenger is supported by Bayesian memory (P≈'.round($probability).'%).',
                    'evidence' => ['hypothesis_memory'],
                ];
                $actions[] = 'Resolve the '.$fieldKey.' conflict with the supported hypothesis before scaling.';
            } elseif ($status === 'rejected' && $selectedIsChallenger) {
                $risks[] = [
                    'key' => 'rejected_hypothesis_conflict_'.$fieldKey,
                    'severity' => 'high',
                    'reason' => 'The selected '.$fieldKey.' uses a challenger previously rejected by Bayesian memory.',
                    'evidence' => ['hypothesis_memory'],
                ];
                $actions[] = 'Do not scale the rejected '.$fieldKey.' challenger without new contradictory evidence.';
            } elseif ($status === 'testing') {
                $risks[] = [
                    'key' => 'hypothesis_still_testing_'.$fieldKey,
                    'severity' => 'medium',
                    'reason' => 'The '.$fieldKey.' hypothesis is still testing; the current value is not proven.',
                    'evidence' => ['hypothesis_memory'],
                ];
            }
        }

        return [
            'risks' => $risks,
            'actions' => $actions,
            'hard_block' => $hardBlock,
        ];
    }

    private function strongestCaseFor(
        float $prelaunchScore,
        array $productAudience,
        array $creative,
        array $learning,
    ): string {
        $reasons = [];
        if ($prelaunchScore >= 75) {
            $reasons[] = 'the overall evidence/readiness score is strong ('.round($prelaunchScore).'/100)';
        }
        if (($productAudience['ready'] ?? false) === true) {
            $reasons[] = 'product-specific audience evidence is available';
        }
        if (($creative['ready'] ?? false) === true) {
            $reasons[] = 'a real Muse creative has a supported product/occasion/format match';
        }
        if (($learning['ready'] ?? false) === true) {
            $reasons[] = 'aggregate first-party paid learning is available';
        }

        return $reasons !== []
            ? 'The strongest case for proceeding is that '.implode(', ', $reasons).'.'
            : 'The strongest case for proceeding is limited; this is primarily an exploratory recommendation.';
    }

    private function pushRisk(
        Collection $risks,
        string $key,
        string $severity,
        string $reason,
        array $evidence,
    ): void {
        $risks->push([
            'key' => $key,
            'severity' => in_array($severity, ['low', 'medium', 'high'], true) ? $severity : 'medium',
            'reason' => trim($reason),
            'evidence' => array_values(array_filter($evidence)),
        ]);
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
}
