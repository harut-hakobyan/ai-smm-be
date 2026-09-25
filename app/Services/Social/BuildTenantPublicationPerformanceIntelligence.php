<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialPublicationPerformanceSnapshot;
use App\Models\Tenant;
use Illuminate\Support\Collection;

final class BuildTenantPublicationPerformanceIntelligence
{
    /** @return array<string,mixed> */
    public function build(Tenant $tenant, int $days = 90): array
    {
        $days = max(14, min(365, $days));

        $snapshots = SocialPublicationPerformanceSnapshot::query()
            ->where('tenant_id', $tenant->id)
            ->where('captured_at', '>=', now()->subDays($days))
            ->orderBy('target_at')
            ->get();

        if ($snapshots->isEmpty()) {
            return [
                'ready' => false,
                'window_days' => $days,
                'publications' => 0,
                'snapshots' => 0,
                'checkpoint_baselines' => [],
                'reliable_patterns' => [],
                'provisional_patterns' => [],
                'growth_patterns' => [],
                'rules' => $this->rules(),
            ];
        }

        $publicationCount = $snapshots
            ->pluck('social_publication_id')
            ->unique()
            ->count();

        $baselines = $snapshots
            ->groupBy('checkpoint')
            ->map(fn (Collection $rows, string $checkpoint): array =>
                $this->checkpointBaseline($checkpoint, $rows)
            )
            ->sortBy(fn (array $row): int =>
                $this->checkpointOrder((string) $row['checkpoint'])
            )
            ->values();

        $patterns = collect();

        foreach (['content_type', 'content_pillar', 'funnel_stage', 'language'] as $dimension) {
            $snapshots
                ->filter(fn ($snapshot): bool =>
                    $this->lineageValue($snapshot->lineage, $dimension) !== null
                )
                ->groupBy(fn ($snapshot): string =>
                    $snapshot->checkpoint.'|'.$dimension.'|'
                    .$this->lineageValue($snapshot->lineage, $dimension)
                )
                ->each(function (Collection $rows) use (
                    $patterns,
                    $dimension,
                ): void {
                    $first = $rows->first();
                    $value = $this->lineageValue(
                        $first?->lineage,
                        $dimension,
                    );

                    if ($value === null) {
                        return;
                    }

                    $patterns->push(
                        $this->pattern(
                            (string) $first->checkpoint,
                            $dimension,
                            $value,
                            $rows,
                        ),
                    );
                });
        }

        // Angles are useful but much more granular, so require a slightly
        // larger evidence threshold before calling them reliable.
        $snapshots
            ->filter(fn ($snapshot): bool =>
                $this->lineageValue($snapshot->lineage, 'angle') !== null
            )
            ->groupBy(fn ($snapshot): string =>
                $snapshot->checkpoint.'|angle|'
                .$this->normalizeKey(
                    (string) $this->lineageValue(
                        $snapshot->lineage,
                        'angle',
                    ),
                )
            )
            ->each(function (Collection $rows) use ($patterns): void {
                $first = $rows->first();
                $value = $this->lineageValue(
                    $first?->lineage,
                    'angle',
                );

                if ($value === null) {
                    return;
                }

                $patterns->push(
                    $this->pattern(
                        (string) $first->checkpoint,
                        'angle',
                        $value,
                        $rows,
                        true,
                    ),
                );
            });

        $sortedPatterns = $patterns
            ->sortByDesc(static fn (array $row): array => [
                $row['confidence'] === 'high'
                    ? 2
                    : ($row['confidence'] === 'medium' ? 1 : 0),
                $row['average_signal_score'] ?? 0,
                $row['sample_size'],
            ])
            ->values();

        $growthPatterns = $snapshots
            ->filter(static fn ($snapshot): bool =>
                is_array($snapshot->delta)
                && isset($snapshot->delta['signal_score'])
                && is_numeric($snapshot->delta['signal_score'])
            )
            ->groupBy('checkpoint')
            ->map(function (Collection $rows, string $checkpoint): array {
                $signalDeltas = $rows
                    ->pluck('delta')
                    ->map(static fn ($delta) =>
                        is_array($delta)
                            && is_numeric($delta['signal_score'] ?? null)
                                ? (float) $delta['signal_score']
                                : null
                    )
                    ->filter(static fn ($value): bool => $value !== null);

                return [
                    'checkpoint' => $checkpoint,
                    'sample_size' => $rows
                        ->pluck('social_publication_id')
                        ->unique()
                        ->count(),
                    'average_signal_delta' => $signalDeltas->isNotEmpty()
                        ? round((float) $signalDeltas->avg(), 3)
                        : null,
                    'median_signal_delta' => $signalDeltas->isNotEmpty()
                        ? round((float) $signalDeltas->median(), 3)
                        : null,
                ];
            })
            ->sortBy(fn (array $row): int =>
                $this->checkpointOrder((string) $row['checkpoint'])
            )
            ->values()
            ->all();

        return [
            'ready' => $publicationCount >= 5,
            'window_days' => $days,
            'publications' => $publicationCount,
            'snapshots' => $snapshots->count(),
            'checkpoint_baselines' => $baselines->all(),
            'reliable_patterns' => $sortedPatterns
                ->whereIn('confidence', ['medium', 'high'])
                ->take(24)
                ->values()
                ->all(),
            'provisional_patterns' => $sortedPatterns
                ->where('confidence', 'low')
                ->take(16)
                ->values()
                ->all(),
            'growth_patterns' => $growthPatterns,
            'rules' => $this->rules(),
        ];
    }

    /** @return array<string,mixed> */
    private function checkpointBaseline(
        string $checkpoint,
        Collection $rows,
    ): array {
        return [
            'checkpoint' => $checkpoint,
            'sample_size' => $rows
                ->pluck('social_publication_id')
                ->unique()
                ->count(),
            'average_reach' => $this->average($rows, 'reach'),
            'average_interactions' => $this->average(
                $rows,
                'total_interactions',
            ),
            'average_engagement_rate' => $this->average(
                $rows,
                'engagement_rate',
            ),
            'average_save_rate' => $this->average($rows, 'save_rate'),
            'average_share_rate' => $this->average($rows, 'share_rate'),
            'average_signal_score' => $this->average(
                $rows,
                'signal_score',
            ),
        ];
    }

    /** @return array<string,mixed> */
    private function pattern(
        string $checkpoint,
        string $dimension,
        string $value,
        Collection $rows,
        bool $granular = false,
    ): array {
        $sample = $rows
            ->pluck('social_publication_id')
            ->unique()
            ->count();
        $totalReach = (int) $rows->sum(
            static fn ($row): int => (int) ($row->reach ?? 0),
        );

        $highMin = $granular ? 6 : 5;
        $mediumMin = $granular ? 4 : 3;

        $confidence = $sample >= $highMin && $totalReach >= 5000
            ? 'high'
            : ($sample >= $mediumMin && $totalReach >= 1500
                ? 'medium'
                : 'low');

        return [
            'checkpoint' => $checkpoint,
            'dimension' => $dimension,
            'value' => $value,
            'sample_size' => $sample,
            'total_reach' => $totalReach,
            'average_reach' => $this->average($rows, 'reach'),
            'average_interactions' => $this->average(
                $rows,
                'total_interactions',
            ),
            'average_engagement_rate' => $this->average(
                $rows,
                'engagement_rate',
            ),
            'average_save_rate' => $this->average($rows, 'save_rate'),
            'average_share_rate' => $this->average($rows, 'share_rate'),
            'average_signal_score' => $this->average(
                $rows,
                'signal_score',
            ),
            'confidence' => $confidence,
        ];
    }

    private function average(Collection $rows, string $field): ?float
    {
        $values = $rows
            ->pluck($field)
            ->filter(static fn ($value): bool => is_numeric($value))
            ->map(static fn ($value): float => (float) $value);

        return $values->isNotEmpty()
            ? round((float) $values->avg(), 3)
            : null;
    }

    private function lineageValue(
        mixed $lineage,
        string $field,
    ): ?string {
        if (! is_array($lineage)) {
            return null;
        }

        $draft = is_array($lineage['draft'] ?? null)
            ? $lineage['draft']
            : [];

        $value = $draft[$field] ?? null;

        return is_string($value) && trim($value) !== ''
            ? trim($value)
            : null;
    }

    private function normalizeKey(string $value): string
    {
        return mb_strtolower(
            trim(preg_replace('/\s+/u', ' ', $value) ?? $value),
        );
    }

    private function checkpointOrder(string $checkpoint): int
    {
        return match ($checkpoint) {
            '1h' => 1,
            '24h' => 2,
            '72h' => 3,
            '7d' => 4,
            default => 99,
        };
    }

    /** @return array<string,mixed> */
    private function rules(): array
    {
        return [
            'comparison_rule' => 'Compare content only at the same post age checkpoint. Never compare a 1h result directly with a 7d result.',
            'preferred_decision_checkpoint' => '24h when enough evidence exists; use 72h/7d for durability and 1h for early velocity.',
            'reliable_requires' => 'Medium/high confidence requires multiple publications and sufficient reach at the same checkpoint age.',
            'provisional_use' => 'Low-confidence patterns are experiment candidates only.',
            'signal_score' => 'Reach adjusted by interaction, save and share rates; it is an internal optimization signal, not a public claim.',
        ];
    }
}
