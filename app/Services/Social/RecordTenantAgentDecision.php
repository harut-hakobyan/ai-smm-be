<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialAgentDecision;
use App\Models\Tenant;

final class RecordTenantAgentDecision
{
    /** @param array<string,mixed> $evidence
     *  @param array<string,mixed> $context
     */
    public function record(
        Tenant $tenant,
        string $agent,
        string $decisionType,
        string $outcome,
        string $confidence,
        ?string $rationale = null,
        array $evidence = [],
        array $context = [],
        ?int $directorRunId = null,
        ?int $draftId = null,
        ?int $publicationId = null,
    ): SocialAgentDecision {
        return SocialAgentDecision::query()->create([
            'tenant_id' => $tenant->id,
            'smm_director_run_id' => $directorRunId,
            'social_content_draft_id' => $draftId,
            'social_publication_id' => $publicationId,
            'agent' => mb_substr(trim($agent), 0, 64),
            'decision_type' => mb_substr(trim($decisionType), 0, 64),
            'outcome' => mb_substr(trim($outcome), 0, 64),
            'confidence' => in_array($confidence, ['low', 'medium', 'high'], true)
                ? $confidence
                : 'low',
            'rationale' => $rationale !== null ? mb_substr(trim($rationale), 0, 3000) : null,
            'evidence' => $evidence,
            'context' => $context,
        ]);
    }
}
