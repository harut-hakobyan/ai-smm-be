<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialTrendSignal;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Builder;

final class BuildTenantTrendIntelligence
{
    /** @return array<string,mixed> */
    public function forPlanner(Tenant $tenant): array
    {
        $settings = $tenant->settings()->first();

        if (($settings?->trend_intelligence_enabled ?? true) !== true) {
            return [
                'enabled' => false,
                'reliable_trends' => [],
                'provisional_trends' => [],
                'rules' => $this->rules(),
            ];
        }

        $this->expire($tenant);

        return [
            'enabled' => true,
            'reliable_trends' => $this->query($tenant)
                ->whereIn('confidence', ['medium', 'high'])
                ->limit(8)
                ->get()
                ->map(fn (SocialTrendSignal $signal): array => $this->row($signal, false))
                ->values()
                ->all(),
            'provisional_trends' => $this->query($tenant)
                ->where('confidence', 'low')
                ->limit(6)
                ->get()
                ->map(fn (SocialTrendSignal $signal): array => $this->row($signal, false))
                ->values()
                ->all(),
            'rules' => $this->rules(),
        ];
    }

    /** @return array<string,mixed> */
    public function dashboard(Tenant $tenant): array
    {
        $settings = $tenant->settings()->first();
        $this->expire($tenant);
        $active = $this->query($tenant)->get();

        return [
            'enabled' => $settings?->trend_intelligence_enabled ?? true,
            'lookback_days' => (int) ($settings?->trend_lookback_days ?? 14),
            'refresh_hours' => (int) ($settings?->trend_refresh_hours ?? 12),
            'active_count' => $active->count(),
            'reliable_count' => $active->whereIn('confidence', ['medium', 'high'])->count(),
            'last_refreshed_at' => SocialTrendSignal::query()
                ->where('tenant_id', $tenant->id)
                ->latest('updated_at')
                ->value('updated_at')?->toIso8601String(),
            'reliable_trends' => $active
                ->whereIn('confidence', ['medium', 'high'])
                ->take(10)
                ->map(fn (SocialTrendSignal $signal): array => $this->row($signal, true))
                ->values()
                ->all(),
            'provisional_trends' => $active
                ->where('confidence', 'low')
                ->take(8)
                ->map(fn (SocialTrendSignal $signal): array => $this->row($signal, true))
                ->values()
                ->all(),
            'rules' => $this->rules(),
        ];
    }

    private function query(Tenant $tenant): Builder
    {
        return SocialTrendSignal::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'active')
            ->where(static fn ($query) => $query
                ->whereNull('expires_at')
                ->orWhere('expires_at', '>', now()))
            ->orderByDesc('overall_score')
            ->orderByDesc('last_seen_at');
    }

    /** @return array<string,mixed> */
    private function row(SocialTrendSignal $signal, bool $withEvidence): array
    {
        return [
            'id' => $signal->id,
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
            'last_seen_at' => $signal->last_seen_at?->toIso8601String(),
            ...($withEvidence ? [
                'uuid' => $signal->uuid,
                'queries' => $signal->queries ?? [],
                'source_domains' => $signal->source_domains ?? [],
                'evidence' => array_slice(is_array($signal->evidence) ? $signal->evidence : [], 0, 6),
                'first_seen_at' => $signal->first_seen_at?->toIso8601String(),
                'expires_at' => $signal->expires_at?->toIso8601String(),
            ] : []),
        ];
    }

    private function expire(Tenant $tenant): void
    {
        SocialTrendSignal::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'active')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->update(['status' => 'expired']);
    }

    /** @return array<string,mixed> */
    private function rules(): array
    {
        return [
            'reliable_requires' => 'At least two distinct recent sources and strong relevance to verified business context.',
            'planner_rule' => 'Only medium/high-confidence trends may materially steer campaign or creative direction.',
            'public_copy_rule' => 'Trend evidence is creative inspiration only. External news claims must not become public business facts unless independently verified in tenant knowledge.',
            'sensitive_topics_excluded' => [
                'politics',
                'elections',
                'war',
                'armed conflict',
                'crime',
                'disasters',
                'deaths',
                'health emergencies',
                'scandals',
            ],
        ];
    }
}
