<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SmmDirectorRun;
use App\Models\SocialAgentDecision;
use App\Models\Tenant;

final class RecordTenantAgentDecision
{
    /**
     * @param array<string,mixed> $evidence
     * @param array<string,mixed> $context
     */
    public function record(
        Tenant $tenant,
        string $type,
        string $outcome,
        string $confidence,
        ?string $rationale = null,
        array $evidence = [],
        array $context = [],
        ?SmmDirectorRun $directorRun = null,
    ): SocialAgentDecision {
        return SocialAgentDecision::query()->create([
            'tenant_id' => $tenant->id,
            'smm_director_run_id' => $directorRun?->id,
            'decision_type' => mb_substr(trim($type), 0, 64),
            'outcome' => mb_substr(trim($outcome), 0, 64),
            'confidence' => in_array($confidence, ['low', 'medium', 'high'], true)
                ? $confidence
                : 'low',
            'rationale' => is_string($rationale) && trim($rationale) !== ''
                ? mb_substr(trim($rationale), 0, 4000)
                : null,
            'evidence' => $evidence,
            'context' => $context,
        ]);
    }
}
