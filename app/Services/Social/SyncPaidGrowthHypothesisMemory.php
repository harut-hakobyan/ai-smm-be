<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\PaidGrowthHypothesis;
use App\Models\PaidGrowthPlan;
use App\Models\Tenant;
use Illuminate\Support\Collection;

final class SyncPaidGrowthHypothesisMemory
{
    /** @return array<string,mixed> */
    public function build(Tenant $tenant, int $limit = 60): array
    {
        $rows = PaidGrowthHypothesis::query()
            ->where('tenant_id', $tenant->id)
            ->latest('updated_at')
            ->limit(max(1, min(200, $limit)))
            ->get()
            ->map(fn (PaidGrowthHypothesis $h): array => $this->row($h))
            ->values();

        return [
            'total' => $rows->count(),
            'status_counts' => $rows->pluck('status')->countBy()->all(),
            'hypotheses' => $rows->all(),
            'rules' => [
                'bayesian_beta_bernoulli' => true,
                'small_samples_cannot_be_confirmed' => true,
                'direct_attributed_orders_preferred' => true,
                'ctr_is_not_a_success_metric' => true,
            ],
        ];
    }

    /** @return array{created:int,updated:int,total:int} */
    public function sync(
        Tenant $tenant,
        PaidGrowthPlan $plan,
        array $learning,
    ): array {
        $plan->loadMissing('items');
        $observations = collect((array) ($learning['prediction_vs_actual'] ?? []))
            ->filter(static fn ($row): bool => is_array($row));

        $created = 0;
        $updated = 0;

        foreach ($plan->items as $item) {
            $experiment = data_get(
                $item->audience_constraints,
                'specialist_council.recommended_next_experiment',
            );
            if (! is_array($experiment)) {
                continue;
            }

            $fieldKey = trim((string) ($experiment['field_key'] ?? ''));
            $control = trim((string) ($experiment['control_value'] ?? ''));
            $challenger = trim((string) ($experiment['challenger'] ?? ''));
            if ($fieldKey === '' || $control === '' || $challenger === '') {
                continue;
            }

            [$left, $right] = $this->canonicalPair($control, $challenger);
            $key = hash('sha256', implode('|', [
                $tenant->id,
                (string) ($item->product_key ?: 'global'),
                $fieldKey,
                mb_strtolower($left),
                mb_strtolower($right),
            ]));

            $hypothesis = PaidGrowthHypothesis::query()->firstOrNew([
                'hypothesis_key' => $key,
            ]);
            $isNew = ! $hypothesis->exists;

            $hypothesis->forceFill([
                'tenant_id' => $tenant->id,
                'product_key' => $item->product_key,
                'field_key' => $fieldKey,
                'control_value' => $control,
                'challenger_value' => $challenger,
                'metadata' => array_merge(
                    is_array($hypothesis->metadata) ? $hypothesis->metadata : [],
                    [
                        'latest_plan_id' => $plan->id,
                        'latest_plan_item_id' => $item->id,
                        'product_name' => $item->product_name,
                        'causal_status' => $experiment['causal_status'] ?? 'not_established',
                        'test_rule' => $experiment['test_rule'] ?? null,
                        'decision_rule' => $experiment['decision_rule'] ?? null,
                    ],
                ),
            ]);

            $this->applyObservations($hypothesis, $observations);
            $hypothesis->save();

            $isNew ? $created++ : $updated++;
        }

        return [
            'created' => $created,
            'updated' => $updated,
            'total' => PaidGrowthHypothesis::query()
                ->where('tenant_id', $tenant->id)
                ->count(),
        ];
    }

    private function applyObservations(
        PaidGrowthHypothesis $hypothesis,
        Collection $observations,
    ): void {
        $scope = $observations->filter(function (array $row) use ($hypothesis): bool {
            if ($hypothesis->product_key !== null
                && (string) ($row['product_key'] ?? '') !== (string) $hypothesis->product_key) {
                return false;
            }

            return true;
        });

        $metric = $this->outcomeMetric($scope);
        [$controlTrials, $controlSuccesses] = $this->variantEvidence(
            $scope,
            $hypothesis->field_key,
            $hypothesis->control_value,
            $metric,
        );
        [$challengerTrials, $challengerSuccesses] = $this->variantEvidence(
            $scope,
            $hypothesis->field_key,
            $hypothesis->challenger_value,
            $metric,
        );

        $ca = 1.0 + $controlSuccesses;
        $cb = 1.0 + max(0, $controlTrials - $controlSuccesses);
        $ha = 1.0 + $challengerSuccesses;
        $hb = 1.0 + max(0, $challengerTrials - $challengerSuccesses);
        $probability = $this->probabilityBetaGreater($ha, $hb, $ca, $cb);
        $controlMean = $ca / ($ca + $cb);
        $challengerMean = $ha / ($ha + $hb);
        $lift = $controlMean > 0
            ? (($challengerMean - $controlMean) / $controlMean) * 100.0
            : null;

        $minPerVariant = min($controlTrials, $challengerTrials);
        $status = match (true) {
            $controlTrials + $challengerTrials === 0 => 'untested',
            $minPerVariant >= 4 && $probability >= 0.80 => 'supported',
            $minPerVariant >= 4 && $probability <= 0.20 => 'rejected',
            default => 'testing',
        };
        $confidence = match (true) {
            $minPerVariant >= 10 && ($probability >= 0.90 || $probability <= 0.10) => 'high',
            $minPerVariant >= 4 && ($probability >= 0.80 || $probability <= 0.20) => 'medium',
            default => 'low',
        };

        $hypothesis->forceFill([
            'status' => $status,
            'outcome_metric' => $metric,
            'control_trials' => $controlTrials,
            'control_successes' => $controlSuccesses,
            'challenger_trials' => $challengerTrials,
            'challenger_successes' => $challengerSuccesses,
            'control_alpha' => round($ca, 4),
            'control_beta' => round($cb, 4),
            'challenger_alpha' => round($ha, 4),
            'challenger_beta' => round($hb, 4),
            'probability_challenger_better' => round($probability, 6),
            'expected_lift_percent' => $lift !== null ? round($lift, 2) : null,
            'confidence' => $confidence,
            'evidence_count' => $controlTrials + $challengerTrials,
            'last_evidence_at' => ($controlTrials + $challengerTrials) > 0 ? now() : null,
        ]);
    }

    /** @return array{0:int,1:int} */
    private function variantEvidence(
        Collection $rows,
        string $fieldKey,
        string $value,
        string $metric,
    ): array {
        $matched = $rows->filter(static function (array $row) use ($fieldKey, $value): bool {
            $fields = is_array($row['meta_fields'] ?? null) ? $row['meta_fields'] : [];
            return mb_strtolower(trim((string) ($fields[$fieldKey] ?? '')))
                === mb_strtolower(trim($value));
        });

        $successes = $matched->filter(
            fn (array $row): bool => $this->isSuccess($row, $metric),
        )->count();

        return [$matched->count(), $successes];
    }

    private function outcomeMetric(Collection $rows): string
    {
        if ($rows->contains(static fn (array $row): bool =>
            (int) ($row['attributed_order_count'] ?? 0) > 0)) {
            return 'direct_attributed_order';
        }

        if ($rows->contains(static fn (array $row): bool =>
            (float) ($row['purchase_actions'] ?? 0) > 0)) {
            return 'platform_purchase';
        }

        return 'commercial_signal';
    }

    private function isSuccess(array $row, string $metric): bool
    {
        return match ($metric) {
            'direct_attributed_order' => (int) ($row['attributed_order_count'] ?? 0) > 0,
            'platform_purchase' => (float) ($row['purchase_actions'] ?? 0) > 0,
            default => ((float) ($row['lead_actions'] ?? 0)
                + (float) ($row['message_conversations'] ?? 0)) > 0,
        };
    }

    /** @return array{0:string,1:string} */
    private function canonicalPair(string $a, string $b): array
    {
        return strcasecmp($a, $b) <= 0 ? [$a, $b] : [$b, $a];
    }

    private function probabilityBetaGreater(
        float $a1,
        float $b1,
        float $a2,
        float $b2,
    ): float {
        $m1 = $a1 / ($a1 + $b1);
        $m2 = $a2 / ($a2 + $b2);
        $v1 = ($a1 * $b1)
            / (((($a1 + $b1) ** 2)) * ($a1 + $b1 + 1.0));
        $v2 = ($a2 * $b2)
            / (((($a2 + $b2) ** 2)) * ($a2 + $b2 + 1.0));
        $sd = sqrt(max(1.0e-12, $v1 + $v2));
        $z = ($m1 - $m2) / $sd;

        return max(0.0, min(1.0, 0.5 * (1.0 + $this->erf($z / sqrt(2.0)))));
    }

    private function erf(float $x): float
    {
        $sign = $x < 0 ? -1.0 : 1.0;
        $x = abs($x);
        $t = 1.0 / (1.0 + 0.3275911 * $x);
        $y = 1.0 - (((((1.061405429 * $t - 1.453152027) * $t)
            + 1.421413741) * $t - 0.284496736) * $t + 0.254829592)
            * $t * exp(-$x * $x);

        return $sign * $y;
    }

    /** @return array<string,mixed> */
    private function row(PaidGrowthHypothesis $h): array
    {
        return [
            'id' => $h->id,
            'uuid' => $h->uuid,
            'product_key' => $h->product_key,
            'product_name' => data_get($h->metadata, 'product_name'),
            'field_key' => $h->field_key,
            'control_value' => $h->control_value,
            'challenger_value' => $h->challenger_value,
            'status' => $h->status,
            'outcome_metric' => $h->outcome_metric,
            'control_trials' => $h->control_trials,
            'control_successes' => $h->control_successes,
            'challenger_trials' => $h->challenger_trials,
            'challenger_successes' => $h->challenger_successes,
            'probability_challenger_better' => $h->probability_challenger_better,
            'probability_percent' => round($h->probability_challenger_better * 100, 2),
            'expected_lift_percent' => $h->expected_lift_percent,
            'confidence' => $h->confidence,
            'evidence_count' => $h->evidence_count,
            'last_evidence_at' => $h->last_evidence_at?->toIso8601String(),
            'metadata' => $h->metadata,
        ];
    }
}
