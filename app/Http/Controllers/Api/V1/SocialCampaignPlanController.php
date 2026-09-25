<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Jobs\PlanTenantSocialCampaignJob;
use App\Models\SmmDirectorRun;
use App\Models\SocialCampaignPlan;
use App\Models\SocialCampaignPlanRun;
use App\Models\Tenant;
use App\Services\Social\ResolveTenantSmmCapabilities;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class SocialCampaignPlanController extends Controller
{
    public function show(
        Tenant $tenant,
        ResolveTenantSmmCapabilities $capabilities,
    ): JsonResponse {
        $resolved = $capabilities->resolve($tenant);
        $active = SocialCampaignPlan::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'active')
            ->with('items')
            ->latest('id')
            ->first();

        $latestRun = SocialCampaignPlanRun::query()
            ->where('tenant_id', $tenant->id)
            ->latest('id')
            ->first();

        return response()->json([
            'data' => [
                'enabled' => ($resolved['stages']['campaign_planner'] ?? false) === true,
                'model' => (string) config(
                    'social.openai.campaign.model',
                    config('social.openai.director.model', 'gpt-5.6'),
                ),
                'latest_run' => $latestRun,
                'active_plan' => $active ? $this->planRow($active) : null,
            ],
        ]);
    }

    public function plan(
        Request $request,
        Tenant $tenant,
        ResolveTenantSmmCapabilities $capabilities,
    ): JsonResponse {
        $this->ensureCanManage($request, $tenant);
        $resolved = $capabilities->resolve($tenant);

        abort_unless(
            filled(config('social.openai.api_key')),
            422,
            'OpenAI API key is not configured.',
        );
        abort_unless(
            ($resolved['stages']['campaign_planner'] ?? false) === true,
            422,
            'Campaign Planner is disabled for this tenant.',
        );

        $director = SmmDirectorRun::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'completed')
            ->whereNotNull('result')
            ->latest('id')
            ->first();

        abort_unless(
            $director !== null,
            422,
            'Run the SMM Director successfully before planning a campaign.',
        );

        $running = SocialCampaignPlanRun::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('status', ['queued', 'running'])
            ->latest('id')
            ->first();

        if ($running) {
            return response()->json(['data' => $running], 202);
        }

        $run = SocialCampaignPlanRun::query()->create([
            'tenant_id' => $tenant->id,
            'smm_director_run_id' => $director->id,
            'status' => 'queued',
            'request' => [
                'trigger' => 'dashboard',
                'triggered_by_user_id' => $request->user()?->id,
                'director_run_id' => $director->id,
                'model' => (string) config(
                    'social.openai.campaign.model',
                    config('social.openai.director.model', 'gpt-5.6'),
                ),
            ],
        ]);

        PlanTenantSocialCampaignJob::dispatch((int) $tenant->id, (int) $run->id);

        return response()->json(['data' => $run], 202);
    }

    /** @return array<string,mixed> */
    private function planRow(SocialCampaignPlan $plan): array
    {
        $plan->loadMissing('items');

        return [
            'id' => $plan->id,
            'uuid' => $plan->uuid,
            'status' => $plan->status,
            'name' => $plan->name,
            'objective' => $plan->objective,
            'confidence' => $plan->confidence,
            'starts_on' => $plan->starts_on?->toDateString(),
            'ends_on' => $plan->ends_on?->toDateString(),
            'planned_at' => $plan->planned_at?->toIso8601String(),
            'items' => $plan->items->map(static fn ($item): array => [
                'id' => $item->id,
                'sequence' => $item->sequence,
                'content_role' => $item->content_role,
                'funnel_stage' => $item->funnel_stage,
                'preferred_format' => $item->preferred_format,
                'language' => $item->language,
                'content_pillar' => $item->content_pillar,
                'angle' => $item->angle,
                'hook_direction' => $item->hook_direction,
                'rationale' => $item->rationale,
                'evidence' => $item->evidence ?? [],
                'used_at' => $item->used_at?->toIso8601String(),
            ])->all(),
        ];
    }

    private function ensureCanManage(Request $request, Tenant $tenant): void
    {
        $membership = $request->user()
            ->tenants()
            ->whereKey($tenant->id)
            ->first();

        abort_unless(
            in_array($membership?->pivot?->role, ['owner', 'admin'], true),
            403,
        );
    }
}
