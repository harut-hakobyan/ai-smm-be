<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Jobs\RunSmmDirectorJob;
use App\Models\SmmDirectorRun;
use App\Models\SocialLearningPattern;
use App\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class SmmDirectorController extends Controller
{
    public function show(
        Tenant $tenant,
        \App\Services\Social\BuildTenantAgentHealth $agentHealth,
        \App\Services\Social\BuildTenantAudienceIntelligence $audience,
        \App\Services\Social\TenantContentFatigue $fatigue,
    ): JsonResponse
    {
        $latest = SmmDirectorRun::query()
            ->where('tenant_id', $tenant->id)
            ->latest('id')
            ->first();

        $runs = SmmDirectorRun::query()
            ->where('tenant_id', $tenant->id)
            ->latest('id')
            ->limit(5)
            ->get();

        $patterns = SocialLearningPattern::query()
            ->where('tenant_id', $tenant->id)
            ->where('platform', 'instagram');

        return response()->json([
            'data' => [
                'shadow_mode' => true,
                'configured' => filled(config('social.openai.api_key')),
                'enabled' => config('social.openai.director.enabled') === true,
                'model' => (string) config('social.openai.director.model', 'gpt-5.6'),
                'latest_run' => $latest,
                'recent_runs' => $runs,
                'learning' => [
                    'patterns' => (clone $patterns)->count(),
                    'reliable_patterns' => (clone $patterns)
                        ->whereIn('confidence', ['medium', 'high'])
                        ->count(),
                    'last_refreshed_at' => (clone $patterns)->max('refreshed_at'),
                ],
                'intelligence' => [
                    'audience' => $audience->forPlanner($tenant),
                    'content_fatigue' => $fatigue->forPlanner($tenant),
                    'agent_health' => $agentHealth->build($tenant),
                ],
                'agents' => [
                    ['name' => 'SMM Director', 'status' => 'installed', 'mode' => 'shadow'],
                    ['name' => 'Strategist', 'status' => 'installed', 'mode' => 'director_strategy'],
                    ['name' => 'Learning', 'status' => 'installed', 'mode' => 'performance_patterns'],
                    ['name' => 'Audience Intelligence', 'status' => 'installed', 'mode' => 'content_performance_patterns'],
                    ['name' => 'Content Fatigue', 'status' => 'installed', 'mode' => 'cross_language_semantic_memory'],
                    ['name' => 'Conversation Intelligence', 'status' => 'installed', 'mode' => 'inbound_analysis'],
                    ['name' => 'Creator', 'status' => 'installed', 'mode' => 'draft_only'],
                    ['name' => 'Critic', 'status' => 'installed', 'mode' => 'quality_gate'],
                    ['name' => 'Calendar Planner', 'status' => 'installed', 'mode' => 'evidence_schedule'],
                    ['name' => 'Visual Creator', 'status' => 'installed', 'mode' => 'asset_draft'],
                    ['name' => 'Visual Critic', 'status' => 'installed', 'mode' => 'visual_quality_gate'],
                    ['name' => 'Approval Gate', 'status' => 'installed', 'mode' => 'human_approval'],
                    ['name' => 'Publisher', 'status' => 'disabled', 'mode' => 'safety_lock'],
                ],
            ],
        ]);
    }

    public function run(
        Request $request,
        Tenant $tenant,
    ): JsonResponse {
        $this->ensureCanManage($request, $tenant);

        abort_unless(filled(config('social.openai.api_key')), 422, 'OpenAI API key is not configured.');
        abort_unless(config('social.openai.director.enabled') === true, 422, 'SMM Director is disabled.');

        $hasInstagram = $tenant->socialConnections()
            ->where('platform', 'instagram')
            ->where('status', 'active')
            ->exists();

        abort_unless($hasInstagram, 422, 'Connect Instagram before running the Director.');

        $running = SmmDirectorRun::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('status', ['queued', 'starting', 'running'])
            ->latest('id')
            ->first();

        if ($running) {
            return response()->json(['data' => $running], 202);
        }

        $run = SmmDirectorRun::query()->create([
            'tenant_id' => $tenant->id,
            'status' => 'queued',
            'request' => [
                'trigger' => 'dashboard',
                'triggered_by_user_id' => $request->user()?->id,
                'model' => (string) config('social.openai.director.model', 'gpt-5.6'),
                'shadow_mode' => true,
            ],
        ]);

        RunSmmDirectorJob::dispatch((int) $tenant->id, (int) $run->id);

        return response()->json(['data' => $run], 202);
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
