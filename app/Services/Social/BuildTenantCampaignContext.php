<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SmmDirectorRun;
use App\Models\SocialCampaignItem;
use App\Models\SocialCampaignPlan;
use App\Models\Tenant;

final class BuildTenantCampaignContext
{
    /** @return array<string,mixed>|null */
    public function forDirectorRun(Tenant $tenant, SmmDirectorRun $directorRun): ?array
    {
        $plan = SocialCampaignPlan::query()
            ->where('tenant_id', $tenant->id)
            ->where('smm_director_run_id', $directorRun->id)
            ->where('status', 'active')
            ->with('items.trendSignal')
            ->latest('id')
            ->first();

        return $plan ? $this->planRow($plan) : null;
    }

    /** @return array<string,mixed> */
    public function dashboard(Tenant $tenant): array
    {
        $this->expireOldPlans($tenant);

        $active = SocialCampaignPlan::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'active')
            ->with('items.trendSignal')
            ->latest('planned_at')
            ->first();

        $recent = SocialCampaignPlan::query()
            ->where('tenant_id', $tenant->id)
            ->withCount('items')
            ->latest('planned_at')
            ->limit(6)
            ->get();

        return [
            'active' => $active ? $this->planRow($active) : null,
            'recent' => $recent->map(static fn (SocialCampaignPlan $plan): array => [
                'uuid' => $plan->uuid,
                'status' => $plan->status,
                'starts_on' => $plan->starts_on?->toDateString(),
                'ends_on' => $plan->ends_on?->toDateString(),
                'horizon_weeks' => $plan->horizon_weeks,
                'objective' => $plan->objective,
                'campaign_theme' => $plan->campaign_theme,
                'confidence' => $plan->confidence,
                'items_count' => $plan->items_count,
                'planned_at' => $plan->planned_at?->toIso8601String(),
            ])->values()->all(),
            'rules' => [
                'role' => 'Campaign planning coordinates multiple posts but never bypasses facts, fatigue, quality review, approval or publishing safeguards.',
                'fallback_rule' => 'If campaign guidance conflicts with verified tenant facts or a safer downstream decision, downstream safeguards win.',
            ],
        ];
    }

    /** @return array<string,mixed> */
    private function planRow(SocialCampaignPlan $plan): array
    {
        return [
            'id' => $plan->id,
            'uuid' => $plan->uuid,
            'status' => $plan->status,
            'director_run_id' => $plan->smm_director_run_id,
            'starts_on' => $plan->starts_on?->toDateString(),
            'ends_on' => $plan->ends_on?->toDateString(),
            'horizon_weeks' => $plan->horizon_weeks,
            'objective' => $plan->objective,
            'campaign_theme' => $plan->campaign_theme,
            'narrative_arc' => $plan->narrative_arc,
            'rationale' => $plan->rationale,
            'confidence' => $plan->confidence,
            'planned_at' => $plan->planned_at?->toIso8601String(),
            'expires_at' => $plan->expires_at?->toIso8601String(),
            'items' => $plan->items
                ->sortBy('sequence')
                ->map(static fn (SocialCampaignItem $item): array => [
                    'id' => $item->id,
                    'recommendation_index' => $item->recommendation_index,
                    'sequence' => $item->sequence,
                    'status' => $item->status,
                    'content_role' => $item->content_role,
                    'theme' => $item->theme,
                    'angle_hint' => $item->angle_hint,
                    'preferred_kind' => $item->preferred_kind,
                    'language' => $item->language,
                    'funnel_stage' => $item->funnel_stage,
                    'audience_intent' => $item->audience_intent,
                    'content_intent' => $item->content_intent,
                    'seasonal_connection' => $item->seasonal_connection,
                    'trend_signal_id' => $item->trend_signal_id,
                    'trend' => $item->trendSignal ? [
                        'topic' => $item->trendSignal->topic,
                        'confidence' => $item->trendSignal->confidence,
                    ] : null,
                    'rationale' => $item->rationale,
                ])
                ->values()
                ->all(),
        ];
    }

    private function expireOldPlans(Tenant $tenant): void
    {
        SocialCampaignPlan::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'active')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', now())
            ->update(['status' => 'completed', 'updated_at' => now()]);
    }
}
