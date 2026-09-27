<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialContentDraft;
use App\Models\Tenant;
use App\Services\OpenAI\OpenAiStructuredResponsesClient;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class ReviseApprovalContentDraft
{
    public function __construct(
        private readonly OpenAiStructuredResponsesClient $openai,
    ) {}

    /**
     * @param array<string,mixed> $routing
     */
    public function revise(
        Tenant $tenant,
        SocialContentDraft $draft,
        string $humanFeedback,
        array $routing,
    ): SocialContentDraft {
        if ($draft->tenant_id !== $tenant->id) {
            throw new RuntimeException(
                'Approval revision draft does not belong to this tenant.',
            );
        }

        if ($draft->status !== 'approved') {
            throw new RuntimeException(
                'Approval feedback can only revise the currently Critic-approved draft.',
            );
        }

        $scope = in_array(
            $routing['scope'] ?? null,
            ['copy', 'visual', 'both'],
            true,
        ) ? (string) $routing['scope'] : 'both';

        $source = is_array($draft->source_snapshot)
            ? $draft->source_snapshot
            : [];

        $decoded = $this->openai->generate(
            'human_approval_content_revision',
            $this->schema(),
            $this->instructions(),
            [
                'business_facts' => $source['business_facts'] ?? [],
                'scope' => $scope,
                'human_feedback' => $humanFeedback,
                'routed_feedback' => [
                    'summary' => $routing['summary'] ?? $humanFeedback,
                    'copy_instructions' =>
                        $routing['copy_instructions'] ?? '',
                    'visual_instructions' =>
                        $routing['visual_instructions'] ?? '',
                    'replace_source' =>
                        (bool) ($routing['replace_source'] ?? false),
                ],
                'current_draft' => [
                    'language' => $draft->language,
                    'content_type' => $draft->content_type,
                    'funnel_stage' => $draft->funnel_stage,
                    'target_audience' => $draft->target_audience,
                    'content_pillar' => $draft->content_pillar,
                    'angle' => $draft->angle,
                    'hook' => $draft->hook,
                    'headline' => $draft->headline,
                    'caption' => $draft->caption,
                    'cta' => $draft->cta,
                    'hashtags' => $draft->hashtags ?? [],
                    'visual_brief' => $draft->visual_brief,
                ],
            ],
            (string) config('social.openai.creator.model', 'gpt-5.6'),
            'medium',
            3200,
        );

        $copyRevision = in_array($scope, ['copy', 'both'], true);
        $visualRevision = in_array($scope, ['visual', 'both'], true);

        return DB::transaction(function () use (
            $tenant,
            $draft,
            $humanFeedback,
            $routing,
            $source,
            $decoded,
            $scope,
            $copyRevision,
            $visualRevision,
        ): SocialContentDraft {
            $feedbackHash = hash('sha256', trim($humanFeedback));

            $existing = SocialContentDraft::query()
                ->where('tenant_id', $tenant->id)
                ->where('supersedes_draft_id', $draft->id)
                ->where(
                    'source_snapshot->human_approval_feedback->feedback_hash',
                    $feedbackHash,
                )
                ->latest('id')
                ->first();

            if ($existing) {
                return $existing;
            }

            $version = (int) SocialContentDraft::query()
                ->where('tenant_id', $tenant->id)
                ->where('draft_group_uuid', $draft->draft_group_uuid)
                ->max('version') + 1;

            $snapshot = $source;
            $snapshot['human_approval_feedback'] = [
                'source' => 'approval',
                'scope' => $scope,
                'comment' => mb_substr(trim($humanFeedback), 0, 2000),
                'feedback_hash' => $feedbackHash,
                'routing' => $routing,
                'received_at' => now()->toIso8601String(),
            ];
            $snapshot['revision'] = [
                'from_draft_id' => $draft->id,
                'from_version' => $draft->version,
                'reason' => 'human_approval_feedback',
                'revised_at' => now()->toIso8601String(),
            ];

            return SocialContentDraft::query()->create([
                'tenant_id' => $tenant->id,
                'smm_director_run_id' => $draft->smm_director_run_id,
                'generation_run_id' => $draft->generation_run_id,
                'draft_group_uuid' => $draft->draft_group_uuid,
                'supersedes_draft_id' => $draft->id,
                'version' => $version,
                'status' => 'draft',
                'language' => $draft->language,
                'content_type' => $draft->content_type,
                'funnel_stage' => $draft->funnel_stage,
                'target_audience' => $draft->target_audience,
                'content_pillar' => $draft->content_pillar,
                'angle' => $draft->angle,
                'hook' => $copyRevision
                    ? $this->requiredText(
                        $decoded['hook'] ?? null,
                        300,
                        'hook',
                    )
                    : $draft->hook,
                'headline' => $copyRevision
                    ? $this->requiredText(
                        $decoded['headline'] ?? null,
                        160,
                        'headline',
                    )
                    : $draft->headline,
                'caption' => $copyRevision
                    ? $this->requiredText(
                        $decoded['caption'] ?? null,
                        2200,
                        'caption',
                    )
                    : $draft->caption,
                'cta' => $copyRevision
                    ? $this->nullableText($decoded['cta'] ?? null, 400)
                    : $draft->cta,
                'hashtags' => $copyRevision
                    ? $this->hashtags($decoded['hashtags'] ?? [])
                    : ($draft->hashtags ?? []),
                'visual_brief' => $visualRevision
                    ? $this->requiredText(
                        $decoded['visual_brief'] ?? null,
                        1200,
                        'visual brief',
                    )
                    : $draft->visual_brief,
                'source_snapshot' => $snapshot,
            ]);
        });
    }

    /** @return array<string,mixed> */
    private function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'hook' => ['type' => 'string'],
                'headline' => ['type' => 'string'],
                'caption' => ['type' => 'string'],
                'cta' => ['type' => 'string'],
                'hashtags' => [
                    'type' => 'array',
                    'maxItems' => 8,
                    'items' => ['type' => 'string'],
                ],
                'visual_brief' => ['type' => 'string'],
                'revision_summary' => ['type' => 'string'],
            ],
            'required' => [
                'hook',
                'headline',
                'caption',
                'cta',
                'hashtags',
                'visual_brief',
                'revision_summary',
            ],
            'additionalProperties' => false,
        ];
    }

    private function instructions(): string
    {
        return <<<'PROMPT'
Revise one Instagram draft in response to a HUMAN approval-change request.

business_facts are the only factual authority. Human feedback controls what should change, but it cannot authorize invented facts, products, prices, guarantees or availability.

Follow scope exactly:
- copy: revise only hook/headline/caption/CTA/hashtags. Keep visual_brief semantically unchanged.
- visual: preserve all copy exactly. Revise only visual_brief.
- both: revise copy and visual_brief.

Preserve language, content type, funnel stage, strategic role and real-business grounding.
The revised visual brief must remain inventory-grounded and must never invent products or flowers the tenant may not have.
If replace_source=true, describe the required real source characteristics without inventing a Media Library asset ID.
Do not publish, schedule or approve anything.
PROMPT;
    }

    private function requiredText(
        mixed $value,
        int $limit,
        string $field,
    ): string {
        if (! is_string($value) || trim($value) === '') {
            throw new RuntimeException(
                'Approval revision returned an empty '.$field.'.',
            );
        }

        return mb_substr(trim($value), 0, $limit);
    }

    private function nullableText(mixed $value, int $limit): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return mb_substr(trim($value), 0, $limit);
    }

    /** @return list<string> */
    private function hashtags(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        return collect($value)
            ->filter(static fn ($tag): bool =>
                is_string($tag)
                && preg_match(
                    '/^#[\pL\pN_]{1,50}$/u',
                    trim($tag),
                ) === 1
            )
            ->map(static fn (string $tag): string => trim($tag))
            ->unique()
            ->take(8)
            ->values()
            ->all();
    }
}
