<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialExperiment;
use App\Models\Tenant;
use App\Services\OpenAI\OpenAiStructuredResponsesClient;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class PlanTenantSocialExperiment
{
    public function __construct(
        private readonly OpenAiStructuredResponsesClient $openai,
        private readonly BuildTenantSmmBriefing $briefing,
        private readonly RecordTenantAgentDecision $decisions,
    ) {}

    public function plan(Tenant $tenant, bool $force = false): SocialExperiment
    {
        $active = SocialExperiment::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'running')
            ->latest('id')
            ->first();

        if ($active && ! $force) {
            return $active->load('variants');
        }

        if ($active && $force) {
            $active->forceFill([
                'status' => 'cancelled',
                'completed_at' => now(),
                'result_summary' => [
                    'outcome' => 'cancelled_for_replan',
                    'confidence' => 'low',
                ],
            ])->save();
        }

        $context = $this->briefing->build($tenant, 120);

        $recent = SocialExperiment::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('status', ['completed', 'cancelled'])
            ->latest('id')
            ->limit(8)
            ->get(['dimension', 'hypothesis', 'result_summary'])
            ->map(static fn (SocialExperiment $experiment): array => [
                'dimension' => $experiment->dimension,
                'hypothesis' => $experiment->hypothesis,
                'result_summary' => $experiment->result_summary ?? [],
            ])
            ->values()
            ->all();

        $decoded = $this->openai->generate(
            'tenant_social_experiment_plan',
            $this->schema(),
            $this->instructions(),
            [
                'business' => $context['business'] ?? [],
                'performance' => $context['performance'] ?? [],
                'learning_patterns' => $context['learning_patterns'] ?? [],
                'audience_intelligence' => $context['audience_intelligence'] ?? [],
                'visual_intelligence' => $context['visual_intelligence'] ?? [],
                'content_fatigue' => $context['content_fatigue'] ?? [],
                'conversation_intelligence' => $context['conversation_intelligence'] ?? [],
                'recent_experiments' => $recent,
                'rules' => [
                    'allowed_dimensions' => [
                        'hook_style',
                        'caption_structure',
                        'cta_style',
                    ],
                    'single_variable_only' => true,
                    'objective' => 'Improve sustainable reach, saves, shares and meaningful interactions.',
                ],
            ],
            (string) config(
                'social.openai.experiments.model',
                config('social.openai.director.model', 'gpt-5.6'),
            ),
            'low',
            2600,
        );

        $dimension = (string) ($decoded['dimension'] ?? '');
        if (! in_array($dimension, ['hook_style', 'caption_structure', 'cta_style'], true)) {
            throw new RuntimeException('Experiment Planner returned an unsupported dimension.');
        }

        return DB::transaction(function () use ($tenant, $decoded, $dimension): SocialExperiment {
            $experiment = SocialExperiment::query()->create([
                'tenant_id' => $tenant->id,
                'status' => 'running',
                'dimension' => $dimension,
                'objective' => mb_substr(trim((string) $decoded['objective']), 0, 191),
                'hypothesis' => mb_substr(trim((string) $decoded['hypothesis']), 0, 3000),
                'rationale' => mb_substr(trim((string) $decoded['rationale']), 0, 3000),
                'planner_confidence' => in_array(
                    $decoded['planner_confidence'] ?? null,
                    ['low', 'medium', 'high'],
                    true,
                ) ? (string) $decoded['planner_confidence'] : 'low',
                'min_posts_per_variant' => 4,
                'min_reach_per_variant' => 1000,
                'max_days' => 30,
                'started_at' => now(),
            ]);

            $variants = is_array($decoded['variants'] ?? null) ? $decoded['variants'] : [];
            if (count($variants) !== 2) {
                throw new RuntimeException('Experiment Planner must return exactly two variants.');
            }

            foreach (['A', 'B'] as $index => $key) {
                $variant = $variants[$index] ?? null;
                if (! is_array($variant)) {
                    throw new RuntimeException('Experiment Planner returned malformed variants.');
                }

                $experiment->variants()->create([
                    'tenant_id' => $tenant->id,
                    'key' => $key,
                    'label' => mb_substr(trim((string) $variant['label']), 0, 191),
                    'instruction' => mb_substr(trim((string) $variant['instruction']), 0, 1600),
                ]);
            }

            $this->decisions->record(
                tenant: $tenant,
                agent: 'experiment_agent',
                decisionType: 'experiment_plan',
                outcome: 'planned',
                confidence: (string) $experiment->planner_confidence,
                rationale: $experiment->rationale,
                evidence: [
                    'experiment_uuid' => $experiment->uuid,
                    'dimension' => $experiment->dimension,
                    'hypothesis' => $experiment->hypothesis,
                    'variants' => $experiment->variants()
                        ->get(['key', 'label', 'instruction'])
                        ->toArray(),
                ],
                context: [
                    'objective' => $experiment->objective,
                    'single_variable_only' => true,
                ],
            );

            return $experiment->load('variants');
        });
    }

    /** @return array<string,mixed> */
    private function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'dimension' => [
                    'type' => 'string',
                    'enum' => ['hook_style', 'caption_structure', 'cta_style'],
                ],
                'objective' => ['type' => 'string'],
                'hypothesis' => ['type' => 'string'],
                'rationale' => ['type' => 'string'],
                'planner_confidence' => [
                    'type' => 'string',
                    'enum' => ['low', 'medium', 'high'],
                ],
                'variants' => [
                    'type' => 'array',
                    'minItems' => 2,
                    'maxItems' => 2,
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'label' => ['type' => 'string'],
                            'instruction' => ['type' => 'string'],
                        ],
                        'required' => ['label', 'instruction'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'required' => [
                'dimension',
                'objective',
                'hypothesis',
                'rationale',
                'planner_confidence',
                'variants',
            ],
            'additionalProperties' => false,
        ];
    }

    private function instructions(): string
    {
        return <<<'PROMPT'
Act as the experimentation strategist for one isolated business tenant's organic Instagram program.

Design exactly one clean two-variant experiment that tests ONE creative variable only.

Allowed dimensions:
- hook_style
- caption_structure
- cta_style

Rules:
- Both variants must remain valid for the tenant's real business facts, languages and campaign strategy.
- Variant instructions are behavioral directions for Creator, not finished copy.
- Do not test discounts, prices, fake urgency, availability, reviews, testimonials, guarantees, opening hours, unsupported claims, or any factual variable.
- Do not use demographic or sensitive-personal inferences.
- Prefer experiments that resolve uncertainty visible in provisional/low-confidence evidence.
- Do not retest a recent experiment that already produced medium/high-confidence evidence unless the supplied evidence materially changed.
- Keep all non-tested creative variables as stable as practical.
- Use only organic Instagram performance evidence such as reach, interactions, saves and shares.
- Low-data hypotheses are allowed, but planner_confidence must reflect the uncertainty.
PROMPT;
    }
}
