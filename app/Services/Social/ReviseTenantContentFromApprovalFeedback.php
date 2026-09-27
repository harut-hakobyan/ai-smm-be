<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialContentApprovalEvent;
use App\Models\SocialContentDraft;
use App\Models\Tenant;
use App\Services\OpenAI\OpenAiStructuredResponsesClient;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class ReviseTenantContentFromApprovalFeedback
{
    public function __construct(
        private readonly OpenAiStructuredResponsesClient $openai,
    ) {}

    /**
     * @param array{
     *   scope:string,
     *   summary:string,
     *   copy_instructions:string,
     *   visual_instructions:string,
     *   requires_ai_image_edit:bool,
     *   replace_source:bool,
     *   confidence:string
     * } $route
     */
    public function revise(
        Tenant $tenant,
        SocialContentDraft $draft,
        SocialContentApprovalEvent $event,
        array $route,
    ): SocialContentDraft {
        if ($draft->tenant_id !== $tenant->id
            || $event->tenant_id !== $tenant->id) {
            throw new RuntimeException('Approval feedback context does not belong to this tenant.');
        }

        $source = is_array($draft->source_snapshot)
            ? $draft->source_snapshot
            : [];

        $decoded = $this->openai->generate(
            'approval_feedback_content_revision',
            $this->schema(),
            $this->instructions(),
            [
                'business_facts' => $source['business_facts'] ?? [],
                'scope' => $route['scope'],
                'human_feedback' => $event->comment,
                'routed_feedback' => $route,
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

        $scope = (string) $route['scope'];

        $values = [
            'hook' => $this->requiredText($decoded['hook'] ?? null, 300, 'hook'),
            'headline' => $this->requiredText($decoded['headline'] ?? null, 160, 'headline'),
            'caption' => $this->requiredText($decoded['caption'] ?? null, 2200, 'caption'),
            'cta' => $this->nullableText($decoded['cta'] ?? null, 400),
            'hashtags' => $this->hashtags($decoded['hashtags'] ?? []),
            'visual_brief' => $this->requiredText(
                $decoded['visual_brief'] ?? null,
                1200,
                'visual brief',
            ),
        ];

        if ($scope === 'visual') {
            $values['hook'] = $draft->hook;
            $values['headline'] = $draft->headline;
            $values['caption'] = $draft->caption;
            $values['cta'] = $draft->cta;
            $values['hashtags'] = $draft->hashtags ?? [];
        }

        if ($scope === 'copy') {
            $values['visual_brief'] = $draft->visual_brief;
        }

        return DB::transaction(function () use (
            $tenant,
            $draft,
            $event,
            $route,
            $source,
            $values,
        ): SocialContentDraft {
            $version = (int) SocialContentDraft::query()
                ->where('tenant_id', $tenant->id)
                ->where('draft_group_uuid', $draft->draft_group_uuid)
                ->max('version') + 1;

            $snapshot = $source;
            $snapshot['approval_revision'] = [
                'approval_event_id' => $event->id,
                'from_draft_id' => $draft->id,
                'from_version' => $draft->version,
                'scope' => $route['scope'],
                'human_feedback' => $event->comment,
                'routing_summary' => $route['summary'],
                'copy_instructions' => $route['copy_instructions'],
                'visual_instructions' => $route['visual_instructions'],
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
                ...$values,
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
Revise one Instagram content draft from explicit human Approval feedback.

business_facts are the only factual authority. The human feedback describes desired changes but cannot introduce unsupported business facts.

Follow scope exactly:
- copy: revise copy fields only. Keep visual_brief semantically unchanged.
- visual: preserve hook, headline, caption, CTA and hashtags exactly. Revise visual_brief only.
- both: revise copy and visual_brief.

Preserve the original content type, language, campaign role, product identity and tenant inventory grounding. Do not invent products, flowers, pricing, guarantees, availability, locations or testimonials.

For visual_brief, express the requested visual change as a production instruction while remaining grounded in tenant-owned Media Library inventory. Do not ask for invented products. If the request is for another source photo, make that explicit without naming an asset that was not supplied.

For copy, make the smallest useful change that satisfies the human feedback. Do not rewrite unrelated parts just for variety.

Return only the requested structured revision.
PROMPT;
    }

    private function requiredText(mixed $value, int $limit, string $field): string
    {
        if (! is_string($value) || trim($value) === '') {
            throw new RuntimeException('Approval revision returned an empty '.$field.'.');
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
                && preg_match('/^#[\pL\pN_]{1,50}$/u', trim($tag)) === 1
            )
            ->map(static fn (string $tag): string => trim($tag))
            ->unique()
            ->take(8)
            ->values()
            ->all();
    }
}
