<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialTrendSignal;
use App\Models\Tenant;

final class BuildTenantTrendIntelligence
{
    /** @return array<string,mixed> */
    public function build(Tenant $tenant): array
    {
        SocialTrendSignal::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'active')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->update(['status' => 'expired']);

        $signals = SocialTrendSignal::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'active')
            ->where(static fn ($query) => $query
                ->whereNull('expires_at')
                ->orWhere('expires_at', '>', now()))
            ->orderByDesc('overall_score')
            ->orderByDesc('last_seen_at')
            ->get();

        return [
            'active_count' => $signals->count(),
            'reliable_trends' => $signals
                ->whereIn('confidence', ['medium', 'high'])
                ->take(8)
                ->map(fn (SocialTrendSignal $signal): array => $this->row($signal))
                ->values()
                ->all(),
            'provisional_trends' => $signals
                ->where('confidence', 'low')
                ->take(6)
                ->map(fn (SocialTrendSignal $signal): array => $this->row($signal))
                ->values()
                ->all(),
            'rules' => [
                'reliable_requires' => 'Trend evidence should have multiple independent recent sources and clear relevance to this tenant before it is treated as reliable.',
                'planner_rule' => 'Only medium/high-confidence trends may materially steer campaign angle selection. Low-confidence trends are exploratory.',
                'public_copy_rule' => 'External trend evidence is inspiration only and is never itself a public factual authority.',
                'sensitive_topics_excluded' => [
                    'politics',
                    'elections',
                    'war',
                    'armed conflict',
                    'security incidents',
                    'disasters',
                    'accidents',
                    'crime',
                    'health emergencies',
                    'deaths',
                    'scandals',
                    'tragedies',
                ],
            ],
        ];
    }

    /** @return array<string,mixed> */
    private function row(SocialTrendSignal $signal): array
    {
        return [
            'uuid' => $signal->uuid,
            'topic' => $signal->topic,
            'category' => $signal->category,
            'summary' => $signal->summary,
            'angle_hint' => $signal->angle_hint,
            'source_count' => $signal->source_count,
            'evidence_count' => $signal->evidence_count,
            'freshness_score' => $signal->freshness_score,
            'momentum_score' => $signal->momentum_score,
            'relevance_score' => $signal->relevance_score,
            'overall_score' => $signal->overall_score,
            'confidence' => $signal->confidence,
            'source_domains' => $signal->source_domains ?? [],
            'last_seen_at' => $signal->last_seen_at?->toIso8601String(),
            'expires_at' => $signal->expires_at?->toIso8601String(),
        ];
    }
}
