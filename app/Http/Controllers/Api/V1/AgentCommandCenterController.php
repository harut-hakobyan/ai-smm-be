<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\SocialAgentEvent;
use App\Models\SocialAssetRequest;
use App\Models\SocialAutopilotRun;
use App\Models\PaidGrowthPlan;
use App\Models\SocialRevenueIntelligenceRun;
use App\Models\SocialAutopilotStep;
use App\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

final class AgentCommandCenterController extends Controller
{
    /** @var array<int,array{key:string,label:string,stage:string}> */
    private const AGENTS = [
        ['key' => 'instagram_sync', 'label' => 'Instagram Sync', 'stage' => 'instagram_sync'],
        ['key' => 'trend_intelligence', 'label' => 'Trend Intelligence', 'stage' => 'trend_intelligence'],
        ['key' => 'market_intelligence', 'label' => 'Market Intelligence', 'stage' => 'market_intelligence'],
        ['key' => 'learning', 'label' => 'Learning', 'stage' => 'learning'],
        ['key' => 'revenue_intelligence', 'label' => 'Revenue Intelligence', 'stage' => 'revenue_intelligence'],
        ['key' => 'director', 'label' => 'SMM Director', 'stage' => 'director'],
        ['key' => 'campaign_planner', 'label' => 'Campaign Planner', 'stage' => 'campaign'],
        ['key' => 'creator', 'label' => 'Creator', 'stage' => 'creator_critic'],
        ['key' => 'critic', 'label' => 'Critic', 'stage' => 'creator_critic'],
        ['key' => 'calendar', 'label' => 'Calendar Planner', 'stage' => 'calendar'],
        ['key' => 'visual_creator', 'label' => 'Visual Creator', 'stage' => 'visual'],
        ['key' => 'visual_critic', 'label' => 'Visual Critic', 'stage' => 'visual'],
        ['key' => 'approval', 'label' => 'Approval', 'stage' => 'approval'],
        ['key' => 'publisher', 'label' => 'Publisher', 'stage' => 'publisher_ready'],
    ];

    public function show(Request $request, Tenant $tenant): JsonResponse
    {
        $runId = $request->integer('run_id');

        $run = SocialAutopilotRun::query()
            ->where('tenant_id', $tenant->id)
            ->when($runId > 0, fn ($query) => $query->whereKey($runId))
            ->with(['steps', 'events'])
            ->latest('id')
            ->first();

        $recent = SocialAutopilotRun::query()
            ->where('tenant_id', $tenant->id)
            ->with('steps')
            ->latest('id')
            ->limit(12)
            ->get();

        $revenueIntelligence = $run
            ? SocialRevenueIntelligenceRun::query()
                ->where('tenant_id', $tenant->id)
                ->where('social_autopilot_run_id', $run->id)
                ->latest('id')
                ->first()
            : null;

        $paidGrowthPlan = PaidGrowthPlan::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'active')
            ->with('items')
            ->latest('id')
            ->first();

        $assetRequests = SocialAssetRequest::query()
            ->where('tenant_id', $tenant->id)
            ->when(
                $run !== null,
                fn ($query) => $query->where('social_autopilot_run_id', $run->id),
            )
            ->latest('id')
            ->limit(30)
            ->get();

        return response()->json([
            'data' => [
                'run' => $run ? $this->runRow($run) : null,
                'pipeline' => $run ? $this->pipeline($run->steps) : $this->emptyPipeline(),
                'events' => $run
                    ? $run->events
                        ->sortByDesc('id')
                        ->take(120)
                        ->values()
                        ->map(fn (SocialAgentEvent $event): array => $this->eventRow($event))
                        ->all()
                    : [],
                'current_agent' => $run ? $this->currentAgent($run) : null,
                'agent_overview' => $run ? $this->agentOverview($run) : [],
                'handoffs' => $run ? $this->handoffs($run) : [],
                'revenue_intelligence' => $revenueIntelligence
                    ? $this->revenueIntelligenceRow($revenueIntelligence)
                    : null,
                'ad_director' => $paidGrowthPlan
                    ? $this->adDirectorRow($paidGrowthPlan)
                    : null,
                'asset_requests' => $assetRequests
                    ->map(fn (SocialAssetRequest $row): array => $this->assetRequestRow($row))
                    ->values()
                    ->all(),
                'recent_runs' => $recent
                    ->map(fn (SocialAutopilotRun $row): array => $this->recentRunRow($row))
                    ->values()
                    ->all(),
            ],
        ]);
    }

    /** @return array<string,mixed> */
    private function revenueIntelligenceRow(
        SocialRevenueIntelligenceRun $run,
    ): array {
        $result = is_array($run->result) ? $run->result : [];

        return [
            'id' => $run->id,
            'uuid' => $run->uuid,
            'status' => $run->status,
            'confidence' => $result['confidence'] ?? null,
            'summary' => $result['summary'] ?? null,
            'market_scope' => $result['market_scope'] ?? [],
            'objective' => $result['objective'] ?? [],
            'funnel_diagnosis' => $result['funnel_diagnosis'] ?? [],
            'portfolio_strategy' => $result['portfolio_strategy'] ?? [],
            'opportunities' => is_array($result['opportunities'] ?? null)
                ? $result['opportunities']
                : [],
            'next_measurements' => $result['next_measurements'] ?? [],
            'data_gaps' => $result['data_gaps'] ?? [],
            'started_at' => $run->started_at?->toIso8601String(),
            'completed_at' => $run->completed_at?->toIso8601String(),
        ];
    }

    /** @return array<string,mixed>|null */
    private function adDirectorRow(PaidGrowthPlan $plan): ?array
    {
        $director = data_get($plan->rules, 'ad_director');

        if (! is_array($director)) {
            return null;
        }

        $plan->loadMissing('items');

        return [
            'plan_id' => $plan->id,
            'plan_uuid' => $plan->uuid,
            'agent' => (string) ($director['agent'] ?? 'ad_director'),
            'decision' => (string) ($director['decision'] ?? 'research'),
            'director_score' => is_numeric($director['director_score'] ?? null)
                ? round((float) $director['director_score'], 2)
                : null,
            'decision_counts' => is_array($director['decision_counts'] ?? null)
                ? $director['decision_counts']
                : [],
            'priority_order' => is_array($director['priority_order'] ?? null)
                ? array_slice($director['priority_order'], 0, 8)
                : [],
            'execution_policy' => is_array($director['execution_policy'] ?? null)
                ? $director['execution_policy']
                : [],
            'rules' => is_array($director['rules'] ?? null)
                ? $director['rules']
                : [],
            'items' => $plan->items->map(static fn ($item): array => [
                'plan_item_id' => $item->id,
                'product_name' => $item->product_name,
                'decision' => (string) data_get(
                    $item->audience_constraints,
                    'ad_director.decision',
                    'research',
                ),
                'director_score' => data_get(
                    $item->audience_constraints,
                    'ad_director.director_score',
                ),
                'reason' => data_get(
                    $item->audience_constraints,
                    'ad_director.reason',
                ),
                'draft_allowed' => (bool) data_get(
                    $item->audience_constraints,
                    'ad_director.gate.ad_draft_allowed',
                    false,
                ),
                'exploit_allowed' => (bool) data_get(
                    $item->audience_constraints,
                    'ad_director.gate.exploit_allowed',
                    false,
                ),
                'budget_share_percent' => $item->budget_share_percent,
            ])->values()->all(),
            'planned_at' => $plan->planned_at?->toIso8601String(),
        ];
    }

    /** @return array<string,mixed> */
    private function assetRequestRow(SocialAssetRequest $request): array
    {
        return [
            'id' => $request->id,
            'uuid' => $request->uuid,
            'status' => $request->status,
            'asset_type' => $request->asset_type,
            'subject' => $request->subject,
            'quantity' => (int) $request->quantity,
            'rationale' => $request->rationale,
            'match_terms' => $request->match_terms ?? [],
            'strategy_context' => $request->strategy_context ?? [],
            'fulfilled_asset_ids' => $request->fulfilled_asset_ids ?? [],
            'requested_at' => $request->requested_at?->toIso8601String(),
            'fulfilled_at' => $request->fulfilled_at?->toIso8601String(),
            'declined_at' => $request->declined_at?->toIso8601String(),
        ];
    }

    /** @return array<string,mixed> */
    private function runRow(SocialAutopilotRun $run): array
    {
        $run->loadMissing(['steps', 'events']);

        $pipeline = $this->pipeline($run->steps);
        $completed = collect($pipeline)
            ->whereIn('status', ['completed', 'skipped'])
            ->count();

        $durationMs = $run->started_at
            ? (int) $run->started_at->diffInMilliseconds(
                $run->completed_at ?? now(),
            )
            : null;

        return [
            'id' => $run->id,
            'uuid' => $run->uuid,
            'status' => $run->status,
            'trigger' => $run->trigger,
            'mode' => $run->mode,
            'error' => $run->error,
            'started_at' => $run->started_at?->toIso8601String(),
            'completed_at' => $run->completed_at?->toIso8601String(),
            'created_at' => $run->created_at?->toIso8601String(),
            'duration_ms' => $durationMs,
            'completed_agents' => $completed,
            'total_agents' => count(self::AGENTS),
            'estimated_cost_usd' => null,
        ];
    }

    /** @param Collection<int,SocialAutopilotStep> $steps @return array<int,array<string,mixed>> */
    private function pipeline(Collection $steps): array
    {
        $byStage = $steps->keyBy('stage');

        return collect(self::AGENTS)->map(function (array $agent) use ($byStage): array {
            /** @var SocialAutopilotStep|null $step */
            $step = $byStage->get($agent['stage']);
            $status = $step?->status ?? 'waiting';

            if ($status === 'pending') {
                $status = 'waiting';
            }

            return [
                'key' => $agent['key'],
                'label' => $agent['label'],
                'stage' => $agent['stage'],
                'status' => $status,
                'attempt' => $step?->attempt ?? 0,
                'started_at' => $step?->started_at?->toIso8601String(),
                'completed_at' => $step?->completed_at?->toIso8601String(),
                'duration_ms' => $step?->started_at
                    ? (int) $step->started_at->diffInMilliseconds(
                        $step->completed_at ?? now(),
                    )
                    : null,
                'error' => $step?->error,
            ];
        })->all();
    }

    /** @return array<int,array<string,mixed>> */
    private function emptyPipeline(): array
    {
        return collect(self::AGENTS)->map(static fn (array $agent): array => [
            ...$agent,
            'status' => 'waiting',
            'attempt' => 0,
            'started_at' => null,
            'completed_at' => null,
            'duration_ms' => null,
            'error' => null,
        ])->all();
    }

    /** @return array<string,mixed> */
    private function eventRow(SocialAgentEvent $event): array
    {
        return [
            'id' => $event->id,
            'agent_key' => $event->agent_key,
            'agent_label' => $this->label($event->agent_key),
            'event_type' => $event->event_type,
            'title' => $event->title,
            'message' => $event->message,
            'input_summary' => $event->input_summary ?? [],
            'output_summary' => $event->output_summary ?? [],
            'metadata' => $event->metadata ?? [],
            'occurred_at' => $event->occurred_at?->toIso8601String(),
        ];
    }

    /** @return array<string,mixed>|null */
    private function currentAgent(SocialAutopilotRun $run): ?array
    {
        $run->loadMissing(['steps', 'events']);
        $running = $run->steps->firstWhere('status', 'running');
        $latestEvent = $run->events
            ->where('agent_key', '!=', 'system')
            ->sortByDesc('id')
            ->first();
        $fallbackStep = $run->steps
            ->whereIn('status', ['completed', 'skipped', 'failed'])
            ->sortByDesc('sequence')
            ->first();

        $agentKey = $running
            ? $this->agentKeysForStage($running->stage)[0]
            : ($latestEvent?->agent_key
                ?? ($fallbackStep
                    ? array_slice(
                        $this->agentKeysForStage($fallbackStep->stage),
                        -1,
                    )[0]
                    : null));

        if (! $agentKey) {
            return null;
        }

        $agentConfig = collect(self::AGENTS)->firstWhere('key', $agentKey);
        $stage = is_array($agentConfig)
            ? (string) $agentConfig['stage']
            : $agentKey;
        /** @var SocialAutopilotStep|null $step */
        $step = $run->steps->firstWhere('stage', $stage);
        $events = $run->events
            ->where('agent_key', $agentKey)
            ->sortByDesc('id')
            ->values();
        /** @var SocialAgentEvent|null $latest */
        $latest = $events->first();

        return [
            'key' => $agentKey,
            'label' => $this->label($agentKey),
            'status' => $run->status === 'waiting_for_asset' && $agentKey === 'director'
                ? 'waiting_for_asset'
                : ($running ? 'running' : ($step?->status ?? 'completed')),
            'description' => $this->description($agentKey),
            'input_summary' => $latest?->input_summary ?? $step?->request ?? [],
            'decision_summary' => $latest?->message,
            'output_summary' => $latest?->output_summary ?? $step?->result ?? [],
            'handoff_to' => $latest?->metadata['handoff_to'] ?? null,
            'duration_ms' => $step?->started_at
                ? (int) $step->started_at->diffInMilliseconds(
                    $step->completed_at ?? now(),
                )
                : null,
            'confidence' => $this->confidence($step),
            'events' => $events
                ->take(8)
                ->map(fn (SocialAgentEvent $event): array => $this->eventRow($event))
                ->all(),
        ];
    }

    /** @return array<int,array<string,mixed>> */
    private function agentOverview(SocialAutopilotRun $run): array
    {
        $run->loadMissing(['steps', 'events']);
        $pipeline = collect($this->pipeline($run->steps))->keyBy('key');

        return collect(self::AGENTS)->map(function (array $agent) use ($run, $pipeline): array {
            /** @var SocialAgentEvent|null $event */
            $event = $run->events
                ->where('agent_key', $agent['key'])
                ->sortByDesc('id')
                ->first();
            $pipe = $pipeline->get($agent['key']) ?? [];

            return [
                'key' => $agent['key'],
                'label' => $agent['label'],
                'status' => $pipe['status'] ?? 'waiting',
                'summary' => $event?->message
                    ?? $this->fallbackSummary(
                        $agent['key'],
                        (string) ($pipe['status'] ?? 'waiting'),
                    ),
                'handoff_to' => $event?->metadata['handoff_to'] ?? null,
            ];
        })->all();
    }

    /** @return array<int,array<string,mixed>> */
    private function handoffs(SocialAutopilotRun $run): array
    {
        return $run->events
            ->filter(static fn (SocialAgentEvent $event): bool =>
                filled($event->metadata['handoff_to'] ?? null)
            )
            ->map(fn (SocialAgentEvent $event): array => [
                'from' => $event->agent_key,
                'from_label' => $this->label($event->agent_key),
                'to' => (string) $event->metadata['handoff_to'],
                'to_label' => $this->label((string) $event->metadata['handoff_to']),
                'message' => $event->message,
                'occurred_at' => $event->occurred_at?->toIso8601String(),
            ])
            ->values()
            ->all();
    }

    /** @return array<string,mixed> */
    private function recentRunRow(SocialAutopilotRun $run): array
    {
        $pipeline = $this->pipeline($run->steps);

        return [
            'id' => $run->id,
            'uuid' => $run->uuid,
            'status' => $run->status,
            'trigger' => $run->trigger,
            'mode' => $run->mode,
            'started_at' => $run->started_at?->toIso8601String(),
            'completed_at' => $run->completed_at?->toIso8601String(),
            'created_at' => $run->created_at?->toIso8601String(),
            'completed_agents' => collect($pipeline)
                ->whereIn('status', ['completed', 'skipped'])
                ->count(),
            'total_agents' => count(self::AGENTS),
            'estimated_cost_usd' => null,
        ];
    }

    /** @return array<int,string> */
    private function agentKeysForStage(string $stage): array
    {
        return match ($stage) {
            'creator_critic' => ['creator', 'critic'],
            'visual' => ['visual_creator', 'visual_critic'],
            'campaign' => ['campaign_planner'],
            'publisher_ready' => ['publisher'],
            default => [$stage],
        };
    }

    private function label(string $key): string
    {
        $agent = collect(self::AGENTS)->firstWhere('key', $key);

        if (is_array($agent)) {
            return (string) $agent['label'];
        }

        return match ($key) {
            'system' => 'System',
            default => ucwords(str_replace('_', ' ', $key)),
        };
    }

    private function description(string $key): string
    {
        return match ($key) {
            'trend_intelligence' => 'Finds and packages fresh, relevant market and trend signals for planning.',
            'market_intelligence' => 'Researches current external demand, competition, timing, market gaps and broad buyer hypotheses from auditable public web evidence.',
            'revenue_intelligence' => 'Ranks tenant-specific commercial opportunities for orders and revenue using market signals, tenant performance, seasonality, and execution readiness.',
            'director' => 'Chooses the execution strategy from Revenue Intelligence, business context, trends, and learning.',
            'creator' => 'Creates tenant-grounded content drafts from the active strategy.',
            'critic' => 'Scores content quality and requests revisions until policy requirements are met.',
            'visual_creator' => 'Selects real media first and prepares grounded visual assets.',
            'visual_critic' => 'Checks AI-modified visual quality and factual visual safety.',
            'publisher' => 'Moves approved content toward scheduled or automatic publishing.',
            default => 'Processes its part of the Autopilot workflow and hands results forward.',
        };
    }

    private function confidence(?SocialAutopilotStep $step): mixed
    {
        if (! $step) {
            return null;
        }

        $result = is_array($step->result) ? $step->result : [];

        return $result['confidence']
            ?? $result['result']['confidence']
            ?? null;
    }

    private function fallbackSummary(string $key, string $status): string
    {
        return match ($status) {
            'completed' => $this->label($key).' completed this run successfully.',
            'skipped' => $this->label($key).' was skipped for this run.',
            'failed' => $this->label($key).' failed during this run.',
            'running' => $this->label($key).' is processing now.',
            default => $this->label($key).' is waiting for its turn in the current run.',
        };
    }
}
