<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Jobs\RunSmmDirectorJob;
use App\Models\SmmDirectorRun;
use App\Models\SocialLearningPattern;
use App\Models\Tenant;
use App\Services\Social\ResolveTenantSmmCapabilities;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class SmmDirectorController extends Controller
{
    public function show(
        Tenant $tenant,
        ResolveTenantSmmCapabilities $capabilities,
    ): JsonResponse {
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

        $resolved = $capabilities->resolve($tenant);

        return response()->json([
            'data' => [
                'mode' => $resolved['mode'],
                'capabilities' => $resolved,
                'shadow_mode' => in_array($resolved['mode'], ['manual', 'draft'], true),
                'configured' => filled(config('social.openai.api_key')),
                'enabled' => ($resolved['stages']['director'] ?? false) === true,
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
                'agents' => [
                    ['name' => 'SMM Director', 'status' => ($resolved['stages']['director'] ?? false) ? 'enabled' : 'disabled', 'mode' => 'strategy'],
                    ['name' => 'Campaign Planner', 'status' => ($resolved['stages']['campaign_planner'] ?? false) ? 'enabled' : 'disabled', 'mode' => 'campaign_strategy'],
                    ['name' => 'Learning', 'status' => ($resolved['stages']['learning'] ?? false) ? 'enabled' : 'disabled', 'mode' => 'performance_patterns'],
                    ['name' => 'Trend Intelligence', 'status' => ($resolved['stages']['trend_intelligence'] ?? false) ? 'enabled' : 'disabled', 'mode' => 'external_signals'],
                    ['name' => 'Reel Intelligence', 'status' => ($resolved['stages']['reel_intelligence'] ?? false) ? 'enabled' : 'disabled', 'mode' => 'video_learning'],
                    ['name' => 'Conversation Intelligence', 'status' => ($resolved['stages']['conversation_intelligence'] ?? false) ? 'enabled' : 'disabled', 'mode' => 'inbound_analysis'],
                    ['name' => 'Creator', 'status' => ($resolved['stages']['creator'] ?? false) ? 'enabled' : 'disabled', 'mode' => 'content_generation'],
                    ['name' => 'Critic', 'status' => ($resolved['stages']['critic'] ?? false) ? 'enabled' : 'disabled', 'mode' => 'quality_gate'],
                    ['name' => 'Calendar Planner', 'status' => ($resolved['stages']['calendar'] ?? false) ? 'enabled' : 'disabled', 'mode' => 'evidence_schedule'],
                    ['name' => 'Visual Creator', 'status' => ($resolved['stages']['visual_creator'] ?? false) ? 'enabled' : 'disabled', 'mode' => 'asset_generation'],
                    ['name' => 'Visual/Reel Critic', 'status' => ($resolved['stages']['visual_critic'] ?? false) ? 'enabled' : 'disabled', 'mode' => 'visual_quality_gate'],
                    ['name' => 'Experiment Agent', 'status' => ($resolved['stages']['experiments'] ?? false) ? 'enabled' : 'disabled', 'mode' => 'controlled_learning'],
                    ['name' => 'Approval Gate', 'status' => ($resolved['stages']['approval_gate'] ?? false) ? 'enabled' : 'manual', 'mode' => $resolved['approval_mode']],
                    ['name' => 'Publisher', 'status' => ($resolved['stages']['publisher'] ?? false) ? 'enabled' : 'disabled', 'mode' => $resolved['automatic_publishing_allowed'] ? 'autopilot' : 'approved_only'],
                ],
            ],
        ]);
    }

    public function run(
        Request $request,
        Tenant $tenant,
        ResolveTenantSmmCapabilities $capabilities,
    ): JsonResponse {
        $this->ensureCanManage($request, $tenant);
        $resolved = $capabilities->resolve($tenant);

        abort_unless(filled(config('social.openai.api_key')), 422, 'OpenAI API key is not configured.');
        abort_unless(
            ($resolved['stages']['director'] ?? false) === true,
            422,
            'SMM Director is disabled for this tenant.',
        );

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
                'mode' => $resolved['mode'],
                'director_authority' => 'advisory_only',
                'shadow_mode' => in_array($resolved['mode'], ['manual', 'draft'], true),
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
