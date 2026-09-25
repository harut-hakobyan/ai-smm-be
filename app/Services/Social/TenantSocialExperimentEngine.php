<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialContentDraft;
use App\Models\SocialExperiment;
use App\Models\SocialExperimentAssignment;
use App\Models\SocialExperimentVariant;
use App\Models\Tenant;

final class TenantSocialExperimentEngine
{
    public function __construct(
        private readonly RecordTenantAgentDecision $decisions,
    ) {}

    /**
     * @param list<string> $keys
     * @return array<int,array<string,mixed>|null>
     */
    public function variantsForBatch(Tenant $tenant, array $keys): array
    {
        $experiment = SocialExperiment::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'running')
            ->with(['variants' => static fn ($query) => $query->withCount('assignments')])
            ->latest('id')
            ->first();

        if (! $experiment || $experiment->variants->count() !== 2) {
            return array_fill(0, count($keys), null);
        }

        if ($experiment->started_at
            && $experiment->started_at->addDays($experiment->max_days)->isPast()) {
            return array_fill(0, count($keys), null);
        }

        $counts = $experiment->variants
            ->mapWithKeys(static fn (SocialExperimentVariant $variant): array => [
                $variant->id => (int) $variant->assignments_count,
            ])
            ->all();

        $contexts = [];

        foreach ($keys as $key) {
            $minimum = min($counts);
            $candidates = $experiment->variants
                ->filter(static fn (SocialExperimentVariant $variant): bool =>
                    ($counts[$variant->id] ?? 0) === $minimum
                )
                ->sortBy('id')
                ->values();

            $index = $candidates->count() > 1
                ? hexdec(substr(hash('sha256', $tenant->id.'|'.$key), 0, 8))
                    % $candidates->count()
                : 0;

            /** @var SocialExperimentVariant $variant */
            $variant = $candidates[$index];
            $counts[$variant->id] = ($counts[$variant->id] ?? 0) + 1;

            $contexts[] = [
                'experiment_id' => $experiment->id,
                'experiment_uuid' => $experiment->uuid,
                'dimension' => $experiment->dimension,
                'objective' => $experiment->objective,
                'hypothesis' => $experiment->hypothesis,
                'variant_id' => $variant->id,
                'variant_key' => $variant->key,
                'variant_label' => $variant->label,
                'variant_instruction' => $variant->instruction,
            ];
        }

        return $contexts;
    }

    /** @param array<string,mixed> $context */
    public function attach(
        Tenant $tenant,
        array $context,
        SocialContentDraft $draft,
    ): ?SocialExperimentAssignment {
        $experimentId = (int) ($context['experiment_id'] ?? 0);
        $variantId = (int) ($context['variant_id'] ?? 0);

        if ($experimentId <= 0 || $variantId <= 0 || $draft->tenant_id !== $tenant->id) {
            return null;
        }

        $variant = SocialExperimentVariant::query()
            ->where('tenant_id', $tenant->id)
            ->where('social_experiment_id', $experimentId)
            ->whereKey($variantId)
            ->whereHas('experiment', static fn ($query) => $query->where('status', 'running'))
            ->first();

        if (! $variant) {
            return null;
        }

        $assignment = SocialExperimentAssignment::query()->updateOrCreate(
            [
                'tenant_id' => $tenant->id,
                'social_content_draft_id' => $draft->id,
            ],
            [
                'social_experiment_id' => $experimentId,
                'social_experiment_variant_id' => $variant->id,
                'assigned_at' => now(),
            ],
        );

        $this->decisions->record(
            tenant: $tenant,
            agent: 'experiment_agent',
            decisionType: 'experiment_assignment',
            outcome: 'assigned',
            confidence: 'high',
            rationale: 'Balanced controlled experiment assignment for one creative variable.',
            evidence: [
                'experiment_uuid' => $context['experiment_uuid'] ?? null,
                'dimension' => $context['dimension'] ?? null,
                'variant_key' => $variant->key,
                'variant_label' => $variant->label,
            ],
            context: [
                'hypothesis' => $context['hypothesis'] ?? null,
                'instruction' => $variant->instruction,
            ],
            draftId: (int) $draft->id,
        );

        return $assignment;
    }
}
