<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\PaidGrowthMetaExecution;
use App\Models\Tenant;
use Illuminate\Support\Collection;

final class BuildPaidGrowthLearningIntelligence
{
    /** @return array<string,mixed> */
    public function build(Tenant $tenant, int $days = 120): array
    {
        $days = max(30, min(365, $days));

        $executions = PaidGrowthMetaExecution::query()
            ->where('tenant_id', $tenant->id)
            ->whereNotNull('ad_id')
            ->where('created_at', '>=', now()->subDays($days))
            ->with([
                'package.draft.item',
                'latestPerformanceSnapshot',
            ])
            ->latest('id')
            ->limit(300)
            ->get();

        $rows = $executions
            ->map(fn (PaidGrowthMetaExecution $execution): ?array =>
                $this->executionRow($execution)
            )
            ->filter()
            ->values();

        $measured = $rows->count();
        $impressions = (int) $rows->sum('impressions');
        $commercialEvents = (float) $rows->sum(
            static fn (array $row): float =>
                (float) $row['message_conversations']
                + (float) $row['lead_actions']
                + (float) $row['purchase_actions'],
        );

        $patterns = $this->fieldPatterns($rows);

        return [
            'window_days' => $days,
            'ready' => $measured >= 2 && $impressions >= 1500,
            'measured_executions' => $measured,
            'total_impressions' => $impressions,
            'commercial_events' => round($commercialEvents, 2),
            'spend_by_currency' => $this->sumByCurrency($rows, 'spend'),
            'purchase_value_by_currency' => $this->sumByCurrency($rows, 'purchase_value'),
            'reliable_field_patterns' => $patterns
                ->whereIn('confidence', ['medium', 'high'])
                ->take(30)
                ->values()
                ->all(),
            'provisional_field_patterns' => $patterns
                ->where('confidence', 'low')
                ->take(30)
                ->values()
                ->all(),
            'prediction_calibration' => $this->calibration($rows),
            'prediction_vs_actual' => $rows
                ->map(static fn (array $row): array => [
                    'execution_id' => $row['execution_id'],
                    'plan_item_id' => $row['plan_item_id'],
                    'product_name' => $row['product_name'],
                    'predicted_priority' => $row['predicted_priority'],
                    'predicted_confidence' => $row['predicted_confidence'],
                    'impressions' => $row['impressions'],
                    'spend' => $row['spend'],
                    'currency' => $row['currency'],
                    'message_conversations' => $row['message_conversations'],
                    'lead_actions' => $row['lead_actions'],
                    'purchase_actions' => $row['purchase_actions'],
                    'purchase_value' => $row['purchase_value'],
                    'reported_roas' => $row['reported_roas'],
                    'observed_at' => $row['observed_at'],
                ])
                ->take(40)
                ->values()
                ->all(),
            'rules' => [
                'aggregates_only' => true,
                'customer_pii_in_ai_context' => false,
                'raw_dm_text_in_ai_context' => false,
                'observational_not_causal' => true,
                'controlled_experiments_are_stronger_evidence' => true,
                'do_not_infer_personal_demographics' => true,
            ],
        ];
    }

    /** @return array<string,mixed>|null */
    private function executionRow(PaidGrowthMetaExecution $execution): ?array
    {
        $snapshot = $execution->latestPerformanceSnapshot;
        $item = $execution->package?->draft?->item;

        if (! $snapshot || ! $item) {
            return null;
        }

        $derived = is_array($snapshot->derived_metrics)
            ? $snapshot->derived_metrics
            : [];
        $fields = is_array(data_get(
            $item->audience_constraints,
            'meta_field_recommendations',
        )) ? data_get(
            $item->audience_constraints,
            'meta_field_recommendations',
        ) : [];

        return [
            'execution_id' => $execution->id,
            'plan_item_id' => $item->id,
            'product_name' => $item->product_name,
            'predicted_priority' => (float) ($item->priority_score ?? 0),
            'predicted_confidence' => (float) ($item->confidence ?? 0),
            'currency' => $snapshot->account_currency ?: 'UNKNOWN',
            'spend' => (float) ($snapshot->spend ?? 0),
            'impressions' => (int) ($snapshot->impressions ?? 0),
            'clicks' => (int) ($snapshot->clicks ?? 0),
            'reach' => (int) ($snapshot->reach ?? 0),
            'message_conversations' => (float) ($derived['message_conversations'] ?? 0),
            'lead_actions' => (float) ($derived['lead_actions'] ?? 0),
            'purchase_actions' => (float) ($derived['purchase_actions'] ?? 0),
            'purchase_value' => (float) ($derived['purchase_value'] ?? 0),
            'reported_roas' => is_numeric($derived['reported_roas'] ?? null)
                ? (float) $derived['reported_roas']
                : null,
            'ctr_percent' => is_numeric($derived['ctr_percent'] ?? null)
                ? (float) $derived['ctr_percent']
                : null,
            'meta_fields' => collect($fields)
                ->filter(static fn ($field): bool => is_array($field))
                ->map(static fn (array $field): string => trim((string) ($field['value'] ?? '')))
                ->filter()
                ->all(),
            'observed_at' => $snapshot->observed_at?->toIso8601String(),
        ];
    }

    /** @return Collection<int,array<string,mixed>> */
    private function fieldPatterns(Collection $rows): Collection
    {
        $dimensions = [
            'campaign_objective',
            'conversion_location',
            'performance_goal',
            'age_range',
            'gender',
            'languages',
            'audience_strategy',
            'detailed_targeting',
            'placements',
            'ad_format',
            'call_to_action',
            'schedule',
            'copy_angle',
        ];

        $flat = $rows->flatMap(static function (array $row) use ($dimensions): array {
            $result = [];
            foreach ($dimensions as $field) {
                $value = trim((string) ($row['meta_fields'][$field] ?? ''));
                if ($value === '') {
                    continue;
                }
                $result[] = [...$row, 'field_key' => $field, 'field_value' => $value];
            }
            return $result;
        });

        return $flat
            ->groupBy(static fn (array $row): string =>
                $row['field_key'].'|'.mb_strtolower($row['field_value'])
            )
            ->map(function (Collection $group): array {
                $first = $group->first();
                $executions = $group->pluck('execution_id')->unique()->count();
                $impressions = (int) $group->sum('impressions');
                $clicks = (int) $group->sum('clicks');
                $messages = (float) $group->sum('message_conversations');
                $leads = (float) $group->sum('lead_actions');
                $purchases = (float) $group->sum('purchase_actions');
                $commercialEvents = $messages + $leads + $purchases;
                $currencies = $group->pluck('currency')->filter()->unique()->values();
                $singleCurrency = $currencies->count() === 1 ? (string) $currencies->first() : null;
                $spend = (float) $group->sum('spend');

                return [
                    'field_key' => $first['field_key'],
                    'value' => $first['field_value'],
                    'executions' => $executions,
                    'impressions' => $impressions,
                    'clicks' => $clicks,
                    'message_conversations' => round($messages, 2),
                    'lead_actions' => round($leads, 2),
                    'purchase_actions' => round($purchases, 2),
                    'ctr_percent' => $impressions > 0
                        ? round(($clicks / $impressions) * 100, 4)
                        : null,
                    'commercial_events_per_1000_impressions' => $impressions > 0
                        ? round(($commercialEvents / $impressions) * 1000, 4)
                        : null,
                    'currency' => $singleCurrency,
                    'spend' => $singleCurrency !== null ? round($spend, 4) : null,
                    'cost_per_commercial_event' => $singleCurrency !== null && $commercialEvents > 0
                        ? round($spend / $commercialEvents, 4)
                        : null,
                    'confidence' => $executions >= 5
                        && $impressions >= 5000
                        && $commercialEvents >= 10
                            ? 'high'
                            : ($executions >= 2
                                && $impressions >= 1500
                                && $commercialEvents >= 3
                                    ? 'medium'
                                    : 'low'),
                    'interpretation' => 'Observed aggregate performance association; not causal unless confirmed by a controlled experiment.',
                ];
            })
            ->sortByDesc(static fn (array $row): array => [
                $row['confidence'] === 'high' ? 2 : ($row['confidence'] === 'medium' ? 1 : 0),
                $row['purchase_actions'],
                $row['message_conversations'],
                $row['commercial_events_per_1000_impressions'] ?? 0,
            ])
            ->values();
    }

    /** @return array<string,array<string,mixed>> */
    private function calibration(Collection $rows): array
    {
        $buckets = [
            'low_0_59' => [0, 59.999],
            'medium_60_79' => [60, 79.999],
            'high_80_100' => [80, 100],
        ];
        $result = [];

        foreach ($buckets as $key => [$min, $max]) {
            $group = $rows->filter(static fn (array $row): bool =>
                $row['predicted_confidence'] >= $min
                && $row['predicted_confidence'] <= $max
            );
            $positive = $group->filter(static fn (array $row): bool =>
                ($row['message_conversations'] + $row['lead_actions'] + $row['purchase_actions']) > 0
            )->count();

            $result[$key] = [
                'executions' => $group->count(),
                'commercial_signal_executions' => $positive,
                'commercial_signal_rate_percent' => $group->count() > 0
                    ? round(($positive / $group->count()) * 100, 2)
                    : null,
            ];
        }

        return $result;
    }

    /** @return array<string,float> */
    private function sumByCurrency(Collection $rows, string $field): array
    {
        return $rows
            ->groupBy('currency')
            ->map(fn (Collection $group): float => round((float) $group->sum($field), 4))
            ->sortKeys()
            ->all();
    }
}
