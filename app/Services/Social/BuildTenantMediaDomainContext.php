<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\Tenant;

final class BuildTenantMediaDomainContext
{
    /** @return array<string,mixed> */
    public function build(Tenant $tenant): array
    {
        $profile = $tenant->businessProfile()->first();

        $knowledge = $tenant->businessKnowledgeItems()
            ->where('active', true)
            ->whereNotNull('verified_at')
            ->latest('verified_at')
            ->limit(24)
            ->get(['kind', 'title', 'content', 'language']);

        return [
            'tenant_name' => $tenant->name,
            'industry' => $profile?->industry,
            'business_name' => $profile?->business_name,
            'description' => $profile?->description
                ? mb_substr(trim((string) $profile->description), 0, 5000)
                : null,
            'brand_tone' => $profile?->brand_tone
                ? mb_substr(trim((string) $profile->brand_tone), 0, 2500)
                : null,
            'ai_instructions' => $profile?->ai_instructions
                ? mb_substr(trim((string) $profile->ai_instructions), 0, 4000)
                : null,
            'city' => $profile?->city,
            'languages' => $profile?->languages ?? [],
            'verified_knowledge' => $knowledge->map(static fn ($item): array => [
                'kind' => $item->kind,
                'title' => mb_substr(trim((string) $item->title), 0, 180),
                'content' => mb_substr(trim((string) $item->content), 0, 900),
                'language' => $item->language,
            ])->values()->all(),
            'rules' => [
                'domain_context_guides_what_is_useful_to_recognize' => true,
                'visual_evidence_is_required_for_each_recognized_entity' => true,
                'tenant_context_is_not_permission_to_invent_visible_objects' => true,
                'confidence_must_drop_when_specific_identification_is_uncertain' => true,
            ],
        ];
    }
}
