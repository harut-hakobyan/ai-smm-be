<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialAgentEvent;
use App\Models\SocialAutopilotRun;
use App\Models\SocialAutopilotStep;
use App\Models\Tenant;

final class TrackAgentActivity
{
    /** @return array<int,string> */
    public function agentsForStage(string $stage): array
    {
        return match ($stage) {
            'creator_critic' => ['creator', 'critic'],
            'asset_check' => ['director'],
            'visual' => ['visual_creator', 'visual_critic'],
            'publisher_ready' => ['publisher'],
            default => [$stage],
        };
    }

    public function runStarted(Tenant $tenant, SocialAutopilotRun $run): void
    {
        $this->event(
            $tenant,
            $run,
            null,
            'system',
            'run_started',
            'Autopilot run started',
            'The AI agent team started processing this Autopilot run.',
        );
    }

    public function runCompleted(Tenant $tenant, SocialAutopilotRun $run): void
    {
        $this->event(
            $tenant,
            $run,
            null,
            'system',
            'run_completed',
            'Autopilot run completed',
            'All required agent stages finished for this run.',
        );
    }

    public function runFailed(
        Tenant $tenant,
        SocialAutopilotRun $run,
        string $message,
    ): void {
        $this->event(
            $tenant,
            $run,
            null,
            'system',
            'run_failed',
            'Autopilot run failed',
            $message,
        );
    }

    public function stepStarted(
        Tenant $tenant,
        SocialAutopilotRun $run,
        SocialAutopilotStep $step,
    ): void {
        $agents = $this->agentsForStage($step->stage);
        $agent = $agents[0] ?? $step->stage;

        $this->event(
            $tenant,
            $run,
            $step,
            $agent,
            'started',
            $this->label($agent).' started',
            $this->startedMessage($step->stage),
            $step->request ?? [],
            [],
            [
                'stage' => $step->stage,
                'attempt' => $step->attempt,
            ],
        );
    }

    /** @param array<string,mixed> $result */
    public function stepCompleted(
        Tenant $tenant,
        SocialAutopilotRun $run,
        SocialAutopilotStep $step,
        array $result,
        string $status,
    ): void {
        foreach ($this->completionEvents($step->stage, $result, $status) as $row) {
            $this->event(
                $tenant,
                $run,
                $step,
                $row['agent'],
                $row['type'],
                $row['title'],
                $row['message'],
                $step->request ?? [],
                $result,
                [
                    'stage' => $step->stage,
                    'status' => $status,
                    'handoff_to' => $row['handoff_to'] ?? null,
                ],
            );
        }
    }

    public function stepFailed(
        Tenant $tenant,
        SocialAutopilotRun $run,
        SocialAutopilotStep $step,
        string $message,
    ): void {
        $agent = $this->agentsForStage($step->stage)[0] ?? $step->stage;

        $this->event(
            $tenant,
            $run,
            $step,
            $agent,
            'failed',
            $this->label($agent).' failed',
            $message,
            $step->request ?? [],
            [],
            ['stage' => $step->stage],
        );
    }

    /**
     * @param array<string,mixed> $input
     * @param array<string,mixed> $output
     * @param array<string,mixed> $metadata
     */
    public function record(
        Tenant $tenant,
        SocialAutopilotRun $run,
        ?SocialAutopilotStep $step,
        string $agent,
        string $type,
        string $title,
        ?string $message = null,
        array $input = [],
        array $output = [],
        array $metadata = [],
    ): void {
        $this->event(
            $tenant,
            $run,
            $step,
            $agent,
            $type,
            $title,
            $message,
            $input,
            $output,
            $metadata,
        );
    }

    /**
     * @param array<string,mixed> $input
     * @param array<string,mixed> $output
     * @param array<string,mixed> $metadata
     */
    private function event(
        Tenant $tenant,
        SocialAutopilotRun $run,
        ?SocialAutopilotStep $step,
        string $agent,
        string $type,
        string $title,
        ?string $message = null,
        array $input = [],
        array $output = [],
        array $metadata = [],
    ): void {
        SocialAgentEvent::query()->create([
            'tenant_id' => $tenant->id,
            'social_autopilot_run_id' => $run->id,
            'social_autopilot_step_id' => $step?->id,
            'agent_key' => $agent,
            'event_type' => $type,
            'title' => $title,
            'message' => $message,
            'input_summary' => $this->compact($input),
            'output_summary' => $this->compact($output),
            'metadata' => $metadata,
            'occurred_at' => now(),
        ]);
    }

    /**
     * @param array<string,mixed> $result
     * @return array<int,array{agent:string,type:string,title:string,message:string,handoff_to?:string}>
     */
    private function completionEvents(
        string $stage,
        array $result,
        string $status,
    ): array {
        if ($status === 'skipped') {
            $agent = $this->agentsForStage($stage)[0] ?? $stage;

            return [[
                'agent' => $agent,
                'type' => 'skipped',
                'title' => $this->label($agent).' skipped',
                'message' => (string) ($result['reason'] ?? 'This agent was skipped for the current run.'),
            ]];
        }

        return match ($stage) {
            'instagram_sync' => [[
                'agent' => 'instagram_sync',
                'type' => 'completed',
                'title' => 'Instagram sync completed',
                'message' => sprintf(
                    'Synced %d media items and %d insight rows.',
                    (int) ($result['synced_media'] ?? 0),
                    (int) ($result['synced_insights'] ?? 0),
                ),
                'handoff_to' => 'trend_intelligence',
            ]],
            'trend_intelligence' => $this->trendEvents($result),
            'learning' => [[
                'agent' => 'learning',
                'type' => 'completed',
                'title' => 'Learning refresh completed',
                'message' => 'Updated reusable performance patterns and experiment learning for the tenant.',
                'handoff_to' => 'revenue_intelligence',
            ]],
            'revenue_intelligence' => [[
                'agent' => 'revenue_intelligence',
                'type' => 'decision',
                'title' => 'Revenue opportunities ranked',
                'message' => sprintf(
                    '%d commercial opportunities ranked for %s. Primary funnel bottleneck: %s.',
                    is_array($result['opportunities'] ?? null)
                        ? count($result['opportunities'])
                        : 0,
                    (string) ($result['primary_objective'] ?? 'orders'),
                    (string) ($result['funnel_bottleneck'] ?? 'unknown'),
                ),
                'handoff_to' => 'director',
            ]],
            'director' => [[
                'agent' => 'director',
                'type' => 'decision',
                'title' => 'Director strategy selected',
                'message' => (string) ($result['summary'] ?? 'Director completed the strategy decision for this run.'),
                'handoff_to' => 'asset_check',
            ]],
            'asset_check' => [[
                'agent' => 'director',
                'type' => $status === 'waiting_for_asset' ? 'waiting' : 'completed',
                'title' => $status === 'waiting_for_asset'
                    ? 'Director is waiting for requested media'
                    : 'Director media requirements satisfied',
                'message' => $status === 'waiting_for_asset'
                    ? sprintf('%d media request(s) need an upload before the same strategy can continue.', (int) ($result['waiting'] ?? 0))
                    : 'Required real media is available. The saved strategy can continue.',
                'handoff_to' => $status === 'waiting_for_asset' ? 'human' : 'campaign_planner',
            ]],
            'campaign' => [[
                'agent' => 'campaign_planner',
                'type' => 'completed',
                'title' => 'Campaign plan prepared',
                'message' => sprintf(
                    'Prepared %d campaign items%s.',
                    (int) ($result['items'] ?? 0),
                    filled($result['name'] ?? null)
                        ? ' for “'.(string) $result['name'].'”'
                        : '',
                ),
                'handoff_to' => 'creator',
            ]],
            'creator_critic' => $this->creatorCriticEvents($result),
            'calendar' => [[
                'agent' => 'calendar',
                'type' => 'completed',
                'title' => 'Calendar plan completed',
                'message' => sprintf(
                    'Scheduled %d content items for this run.',
                    (int) ($result['planned_items'] ?? 0),
                ),
                'handoff_to' => 'visual_creator',
            ]],
            'visual' => $this->visualEvents($result),
            'approval' => [[
                'agent' => 'approval',
                'type' => 'completed',
                'title' => 'Approval stage completed',
                'message' => $this->approvalMessage($result),
                'handoff_to' => 'publisher',
            ]],
            'publisher_ready' => [[
                'agent' => 'publisher',
                'type' => 'handoff',
                'title' => 'Publisher handoff ready',
                'message' => (string) (
                    $result['reason']
                    ?? $result['state']
                    ?? 'Approved content is ready for the Publisher.'
                ),
            ]],
            default => [[
                'agent' => $this->agentsForStage($stage)[0] ?? $stage,
                'type' => 'completed',
                'title' => $this->label($stage).' completed',
                'message' => 'Agent stage completed successfully.',
            ]],
        };
    }

    /** @param array<string,mixed> $result @return array<int,array<string,string>> */
    private function trendEvents(array $result): array
    {
        $state = is_array($result['trend_state'] ?? null)
            ? $result['trend_state']
            : [];
        $status = (string) ($result['status'] ?? 'completed');
        $reliable = (int) ($state['reliable_count'] ?? 0);
        $provisional = (int) ($state['provisional_count'] ?? 0);

        return [
            [
                'agent' => 'trend_intelligence',
                'type' => $status === 'refreshed' ? 'completed' : 'decision',
                'title' => $status === 'refreshed'
                    ? 'Trend scan refreshed'
                    : 'Trend signals reused',
                'message' => sprintf(
                    '%s %d reliable and %d provisional trend signals are available.',
                    $status === 'refreshed'
                        ? 'Fresh scan completed.'
                        : 'Fresh scan was not needed.',
                    $reliable,
                    $provisional,
                ),
                'handoff_to' => 'revenue_intelligence',
            ],
            [
                'agent' => 'trend_intelligence',
                'type' => 'handoff',
                'title' => 'Trend package sent to Revenue Intelligence',
                'message' => sprintf(
                    'Passed %d reliable trend signals into commercial opportunity analysis.',
                    $reliable,
                ),
                'handoff_to' => 'revenue_intelligence',
            ],
        ];
    }

    /** @param array<string,mixed> $result @return array<int,array<string,string>> */
    private function creatorCriticEvents(array $result): array
    {
        $summary = is_array($result['result'] ?? null)
            ? $result['result']
            : [];
        $groups = (int) ($summary['groups'] ?? 0);
        $approved = (int) ($summary['approved'] ?? 0);
        $revision = (int) ($summary['needs_revision'] ?? 0);
        $rejected = (int) ($summary['rejected'] ?? 0);

        return [
            [
                'agent' => 'creator',
                'type' => 'completed',
                'title' => 'Creator produced drafts',
                'message' => sprintf('Created %d content draft groups.', $groups),
                'handoff_to' => 'critic',
            ],
            [
                'agent' => 'critic',
                'type' => 'decision',
                'title' => 'Critic review completed',
                'message' => sprintf(
                    'Approved %d; %d still need revision; %d rejected.',
                    $approved,
                    $revision,
                    $rejected,
                ),
                'handoff_to' => 'calendar',
            ],
        ];
    }

    /** @param array<string,mixed> $result @return array<int,array<string,string>> */
    private function visualEvents(array $result): array
    {
        $summary = is_array($result['result'] ?? null)
            ? $result['result']
            : [];

        return [
            [
                'agent' => 'visual_creator',
                'type' => 'completed',
                'title' => 'Visual Creator prepared assets',
                'message' => sprintf(
                    'Prepared %d visual assets for this run.',
                    (int) ($summary['assets'] ?? 0),
                ),
                'handoff_to' => 'visual_critic',
            ],
            [
                'agent' => 'visual_critic',
                'type' => 'decision',
                'title' => 'Visual review completed',
                'message' => sprintf(
                    'Approved %d; %d need revision; %d rejected.',
                    (int) ($summary['approved'] ?? 0),
                    (int) ($summary['needs_revision'] ?? 0),
                    (int) ($summary['rejected'] ?? 0),
                ),
                'handoff_to' => 'approval',
            ],
        ];
    }

    /** @param array<string,mixed> $result */
    private function approvalMessage(array $result): string
    {
        if (isset($result['ready_for_human_approval'])) {
            return sprintf(
                '%d content items are ready for human approval.',
                (int) $result['ready_for_human_approval'],
            );
        }

        if (isset($result['approved'])) {
            return sprintf(
                'Automatically approved %d content items.',
                (int) $result['approved'],
            );
        }

        return (string) ($result['state'] ?? 'Approval checks finished.');
    }

    private function startedMessage(string $stage): string
    {
        return match ($stage) {
            'trend_intelligence' => 'Checking whether saved trend intelligence is fresh enough for this run.',
            'revenue_intelligence' => 'Ranking the strongest commercial opportunities from tenant performance, purchase intent, market signals, seasonality, and real execution readiness.',
            'director' => 'Reviewing Revenue Intelligence, business context, trends, learning, and campaign priorities.',
            'asset_check' => 'Checking whether the Media Library can satisfy the Director’s concrete visual requirements.',
            'creator_critic' => 'Creator is generating content drafts before Critic quality review.',
            'visual' => 'Preparing grounded visual assets and validating their quality.',
            default => $this->label($stage).' is processing its stage.',
        };
    }

    private function label(string $key): string
    {
        return match ($key) {
            'instagram_sync' => 'Instagram Sync',
            'trend_intelligence' => 'Trend Intelligence',
            'learning' => 'Learning',
            'revenue_intelligence' => 'Revenue Intelligence',
            'director' => 'SMM Director',
            'campaign', 'campaign_planner' => 'Campaign Planner',
            'creator' => 'Creator',
            'critic' => 'Critic',
            'calendar' => 'Calendar Planner',
            'visual_creator' => 'Visual Creator',
            'visual_critic' => 'Visual Critic',
            'approval' => 'Approval',
            'publisher', 'publisher_ready' => 'Publisher',
            default => ucwords(str_replace('_', ' ', $key)),
        };
    }

    /** @param array<string,mixed> $value @return array<string,mixed> */
    private function compact(array $value): array
    {
        $json = json_encode($value);

        if ($json !== false && strlen($json) <= 12000) {
            return $value;
        }

        return [
            'summary' => 'Payload was compacted for the Agent Command Center.',
            'keys' => array_keys($value),
        ];
    }
}
