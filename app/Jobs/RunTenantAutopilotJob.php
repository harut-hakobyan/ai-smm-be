<?php
declare(strict_types=1);

namespace App\Jobs;

use App\Models\SmmDirectorRun;
use App\Models\SocialAutopilotRun;
use App\Models\SocialAutopilotStep;
use App\Models\SocialCampaignPlan;
use App\Models\SocialConnection;
use App\Models\SocialContentCalendarPlan;
use App\Models\SocialContentGenerationRun;
use App\Models\SocialRevenueIntelligenceRun;
use App\Models\SocialVisualAsset;
use App\Models\SocialVisualGenerationRun;
use App\Models\Tenant;
use App\Services\Social\EvaluateDirectorAssetRequirements;
use App\Services\Social\EvaluateTenantSocialExperiments;
use App\Services\Social\InstagramSyncService;
use App\Services\Social\ManageContentApproval;
use App\Services\Social\ManageTenantTrendRefresh;
use App\Services\Social\ManageTenantMarketIntelligence;
use App\Services\Social\PlanTenantContentCalendar;
use App\Services\Social\PlanTenantSocialCampaign;
use App\Services\Social\RefreshSocialLearningPatterns;
use App\Services\Social\ResolveTenantSmmCapabilities;
use App\Services\Social\RunCreatorCriticPipeline;
use App\Services\Social\RunRevenueIntelligence;
use App\Services\Social\RunSmmDirector;
use App\Services\Social\RunVisualAssetPipeline;
use App\Services\Social\TrackAgentActivity;
use App\Services\Social\ValidateTenantPublishableVisual;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use RuntimeException;
use Throwable;

final class RunTenantAutopilotJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 1150;

    public function __construct(
        public readonly int $tenantId,
        public readonly int $runId,
    ) {}

    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('tenant-autopilot-'.$this->tenantId))
                ->expireAfter(1250),
        ];
    }

    public function handle(
        ResolveTenantSmmCapabilities $capabilities,
        InstagramSyncService $instagramSync,
        ManageTenantTrendRefresh $trends,
        ManageTenantMarketIntelligence $market,
        RefreshSocialLearningPatterns $learning,
        EvaluateTenantSocialExperiments $experiments,
        RunRevenueIntelligence $revenueIntelligence,
        RunSmmDirector $director,
        EvaluateDirectorAssetRequirements $assetRequirements,
        PlanTenantSocialCampaign $campaignPlanner,
        RunCreatorCriticPipeline $creatorCritic,
        PlanTenantContentCalendar $calendarPlanner,
        RunVisualAssetPipeline $visualPipeline,
        ManageContentApproval $approval,
        TrackAgentActivity $activity,
        ValidateTenantPublishableVisual $visualValidator,
    ): void {
        $tenant = Tenant::query()
            ->where('status', 'active')
            ->find($this->tenantId);

        $run = SocialAutopilotRun::query()
            ->where('tenant_id', $this->tenantId)
            ->whereKey($this->runId)
            ->first();

        if (! $tenant || ! $run || in_array(
            $run->status,
            ['completed', 'failed', 'cancelled', 'waiting_for_asset'],
            true,
        )) {
            return;
        }

        $resolved = $capabilities->resolve($tenant);

        if ($resolved['autopilot_enabled'] !== true) {
            $this->failRun($run, 'Autopilot was disabled before the run completed.');

            return;
        }

        if ($run->status === 'queued') {
            $alreadyStarted = $run->started_at !== null;

            $run->forceFill([
                'status' => 'running',
                'started_at' => $run->started_at ?? now(),
                'capability_snapshot' => $resolved,
                'mode' => (string) $resolved['mode'],
                'error' => null,
            ])->save();

            if (! $alreadyStarted) {
                $activity->runStarted($tenant, $run);
            }
        }

        $step = SocialAutopilotStep::query()
            ->where('tenant_id', $tenant->id)
            ->where('social_autopilot_run_id', $run->id)
            ->where('status', 'pending')
            ->orderBy('sequence')
            ->first();

        if (! $step) {
            $this->completeRun($run);
            $activity->runCompleted($tenant, $run->refresh());

            return;
        }

        $step->forceFill([
            'status' => 'running',
            'attempt' => ((int) $step->attempt) + 1,
            'started_at' => now(),
            'completed_at' => null,
            'error' => null,
        ])->save();

        $activity->stepStarted($tenant, $run, $step->refresh());

        try {
            $result = $this->execute(
                $tenant,
                $run,
                $step,
                $resolved,
                $instagramSync,
                $trends,
                $market,
                $learning,
                $experiments,
                $revenueIntelligence,
                $director,
                $assetRequirements,
                $campaignPlanner,
                $creatorCritic,
                $calendarPlanner,
                $visualPipeline,
                $approval,
                $visualValidator,
            );

            $stepStatus = is_string($result['_step_status'] ?? null)
                ? (string) $result['_step_status']
                : 'completed';
            unset($result['_step_status']);

            $waitingForAsset = $stepStatus === 'waiting_for_asset';

            $step->forceFill([
                'status' => $stepStatus,
                'result' => $result,
                'completed_at' => $waitingForAsset ? null : now(),
                'error' => null,
            ])->save();

            $activity->stepCompleted(
                $tenant,
                $run,
                $step->refresh(),
                $result,
                $stepStatus,
            );

            if ($waitingForAsset) {
                $run->forceFill([
                    'status' => 'waiting_for_asset',
                    'error' => null,
                    'completed_at' => null,
                ])->save();

                return;
            }

            $pending = SocialAutopilotStep::query()
                ->where('social_autopilot_run_id', $run->id)
                ->where('status', 'pending')
                ->exists();

            if ($pending) {
                self::dispatch($tenant->id, $run->id)
                    ->delay(now()->addSecond());

                return;
            }

            $this->completeRun($run);
            $activity->runCompleted($tenant, $run->refresh());
        } catch (Throwable $exception) {
            $message = mb_substr($exception->getMessage(), 0, 4000);

            $step->forceFill([
                'status' => 'failed',
                'error' => $message,
                'completed_at' => now(),
            ])->save();

            $activity->stepFailed($tenant, $run, $step->refresh(), $message);
            $this->failRun($run, $message);
            $activity->runFailed($tenant, $run->refresh(), $message);

            report($exception);
        }
    }

    /**
     * @param array<string,mixed> $resolved
     * @return array<string,mixed>
     */
    private function execute(
        Tenant $tenant,
        SocialAutopilotRun $run,
        SocialAutopilotStep $step,
        array $resolved,
        InstagramSyncService $instagramSync,
        ManageTenantTrendRefresh $trends,
        ManageTenantMarketIntelligence $market,
        RefreshSocialLearningPatterns $learning,
        EvaluateTenantSocialExperiments $experiments,
        RunRevenueIntelligence $revenueIntelligence,
        RunSmmDirector $director,
        EvaluateDirectorAssetRequirements $assetRequirements,
        PlanTenantSocialCampaign $campaignPlanner,
        RunCreatorCriticPipeline $creatorCritic,
        PlanTenantContentCalendar $calendarPlanner,
        RunVisualAssetPipeline $visualPipeline,
        ManageContentApproval $approval,
        ValidateTenantPublishableVisual $visualValidator,
    ): array {
        return match ($step->stage) {
            'instagram_sync' => $this->syncInstagram($tenant, $instagramSync),
            'trend_intelligence' => $this->refreshTrends(
                $tenant,
                $resolved,
                $trends,
            ),
            'market_intelligence' => $this->refreshMarketIntelligence(
                $tenant,
                $resolved,
                $market,
            ),
            'learning' => $this->refreshLearning(
                $tenant,
                $resolved,
                $learning,
                $experiments,
            ),
            'revenue_intelligence' => $this->runRevenueIntelligence(
                $tenant,
                $run,
                $step,
                $resolved,
                $revenueIntelligence,
            ),
            'director' => $this->runDirector(
                $tenant,
                $run,
                $step,
                $resolved,
                $director,
            ),
            'asset_check' => $this->checkDirectorAssets(
                $tenant,
                $run,
                $step,
                $assetRequirements,
            ),
            'campaign' => $this->runCampaign(
                $tenant,
                $run,
                $resolved,
                $campaignPlanner,
            ),
            'creator_critic' => $this->runCreatorCritic(
                $tenant,
                $run,
                $step,
                $resolved,
                $creatorCritic,
            ),
            'calendar' => $this->runCalendar(
                $tenant,
                $run,
                $resolved,
                $calendarPlanner,
            ),
            'visual' => $this->runVisuals(
                $tenant,
                $run,
                $step,
                $resolved,
                $visualPipeline,
            ),
            'approval' => $this->runApproval(
                $tenant,
                $run,
                $resolved,
                $approval,
                $visualValidator,
            ),
            'publisher_ready' => $this->publisherReady(
                $tenant,
                $run,
                $resolved,
            ),
            default => throw new RuntimeException(
                'Unknown Autopilot stage: '.$step->stage,
            ),
        };
    }

    /** @return array<string,mixed> */
    private function syncInstagram(
        Tenant $tenant,
        InstagramSyncService $service,
    ): array {
        $connection = SocialConnection::query()
            ->where('tenant_id', $tenant->id)
            ->where('platform', 'instagram')
            ->where('status', 'active')
            ->latest('id')
            ->first();

        if (! $connection) {
            throw new RuntimeException('Active Instagram connection is unavailable.');
        }

        $result = $service->sync($connection);

        return [
            'connection_id' => $connection->id,
            'username' => $result['profile']['username'] ?? $connection->username,
            'synced_media' => $result['synced_media'],
            'synced_insights' => $result['synced_insights'],
            'insight_warnings' => $result['insight_warnings'],
        ];
    }

    /** @return array<string,mixed> */
    private function refreshTrends(
        Tenant $tenant,
        array $resolved,
        ManageTenantTrendRefresh $trends,
    ): array {
        if (($resolved['stages']['trend_intelligence'] ?? false) !== true) {
            return [
                '_step_status' => 'skipped',
                'reason' => 'Trend Intelligence is disabled for this tenant.',
            ];
        }

        return $trends->refreshIfNeeded($tenant);
    }

    /** @return array<string,mixed> */
    private function refreshMarketIntelligence(
        Tenant $tenant,
        array $resolved,
        ManageTenantMarketIntelligence $market,
    ): array {
        if (($resolved['stages']['market_intelligence'] ?? false) !== true) {
            return [
                '_step_status' => 'skipped',
                'reason' => 'Market Intelligence is disabled for this tenant.',
            ];
        }

        return $market->refreshIfNeeded(
            $tenant,
            false,
            'autopilot',
        );
    }

    /** @return array<string,mixed> */
    private function refreshLearning(
        Tenant $tenant,
        array $resolved,
        RefreshSocialLearningPatterns $learning,
        EvaluateTenantSocialExperiments $experiments,
    ): array {
        if (($resolved['stages']['learning'] ?? false) !== true) {
            return [
                '_step_status' => 'skipped',
                'reason' => 'Learning agent is disabled for this tenant.',
            ];
        }

        return [
            'learning' => $learning->refresh($tenant),
            'experiments' => ($resolved['stages']['experiments'] ?? false) === true
                ? $experiments->evaluateAll((int) $tenant->id)
                : ['status' => 'skipped', 'reason' => 'Experiment Agent is disabled.'],
        ];
    }

    /** @param array<string,mixed> $resolved @return array<string,mixed> */
    private function runRevenueIntelligence(
        Tenant $tenant,
        SocialAutopilotRun $autopilotRun,
        SocialAutopilotStep $step,
        array $resolved,
        RunRevenueIntelligence $revenueIntelligence,
    ): array {
        if (($resolved['stages']['revenue_intelligence'] ?? false) !== true) {
            return [
                '_step_status' => 'skipped',
                'reason' => 'Revenue Intelligence is disabled for this tenant.',
            ];
        }

        $checkpoint = is_array($step->request)
            ? $step->request
            : [];
        $revenueRunId = is_numeric($checkpoint['revenue_intelligence_run_id'] ?? null)
            ? (int) $checkpoint['revenue_intelligence_run_id']
            : null;

        $run = $revenueRunId
            ? SocialRevenueIntelligenceRun::query()
                ->where('tenant_id', $tenant->id)
                ->where('social_autopilot_run_id', $autopilotRun->id)
                ->whereKey($revenueRunId)
                ->first()
            : null;

        if (! $run) {
            $run = SocialRevenueIntelligenceRun::query()->create([
                'tenant_id' => $tenant->id,
                'social_autopilot_run_id' => $autopilotRun->id,
                'status' => 'queued',
                'request' => [
                    'trigger' => 'autopilot',
                    'autopilot_run_id' => $autopilotRun->id,
                    'autopilot_run_uuid' => $autopilotRun->uuid,
                    'mode' => $autopilotRun->mode,
                    'primary_objective' => 'orders_and_revenue',
                ],
            ]);

            $step->forceFill([
                'request' => [
                    ...$checkpoint,
                    'revenue_intelligence_run_id' => $run->id,
                    'revenue_intelligence_checkpointed_at' => now()->toIso8601String(),
                ],
            ])->save();
        }

        $completed = $run->status === 'completed'
            ? $run
            : $revenueIntelligence->run($tenant, $run);

        $result = is_array($completed->result)
            ? $completed->result
            : [];
        $opportunities = is_array($result['opportunities'] ?? null)
            ? array_slice($result['opportunities'], 0, 5)
            : [];

        return [
            'revenue_intelligence_run_id' => $completed->id,
            'status' => $completed->status,
            'confidence' => $result['confidence'] ?? null,
            'summary' => $result['summary'] ?? null,
            'market_scope' => $result['market_scope'] ?? [],
            'primary_objective' => $result['objective']['primary'] ?? 'orders',
            'funnel_bottleneck' => $result['funnel_diagnosis']['primary_bottleneck'] ?? 'unknown',
            'opportunities' => $opportunities,
        ];
    }

    /** @param array<string,mixed> $resolved @return array<string,mixed> */
    private function runDirector(
        Tenant $tenant,
        SocialAutopilotRun $autopilotRun,
        SocialAutopilotStep $step,
        array $resolved,
        RunSmmDirector $director,
    ): array {
        if (($resolved['stages']['director'] ?? false) !== true) {
            throw new RuntimeException('SMM Director is not enabled for Autopilot.');
        }

        $revenueRunId = $this->stepValue(
            $autopilotRun,
            'revenue_intelligence',
            'revenue_intelligence_run_id',
        );
        $revenueRun = SocialRevenueIntelligenceRun::query()
            ->where('tenant_id', $tenant->id)
            ->where('social_autopilot_run_id', $autopilotRun->id)
            ->whereKey($revenueRunId)
            ->where('status', 'completed')
            ->first();

        if (! $revenueRun) {
            throw new RuntimeException(
                'Revenue Intelligence run is unavailable for Director handoff.',
            );
        }

        $checkpoint = is_array($step->request)
            ? $step->request
            : [];
        $directorRunId = is_numeric($checkpoint['director_run_id'] ?? null)
            ? (int) $checkpoint['director_run_id']
            : null;

        $run = $directorRunId
            ? SmmDirectorRun::query()
                ->where('tenant_id', $tenant->id)
                ->whereKey($directorRunId)
                ->first()
            : null;

        if (! $run) {
            $run = SmmDirectorRun::query()->create([
                'tenant_id' => $tenant->id,
                'status' => 'queued',
                'request' => [
                    'trigger' => 'autopilot',
                    'autopilot_run_id' => $autopilotRun->id,
                    'autopilot_run_uuid' => $autopilotRun->uuid,
                    'mode' => $autopilotRun->mode,
                    'model' => (string) config('social.openai.director.model', 'gpt-5.6'),
                    'revenue_intelligence_run_id' => $revenueRun->id,
                    'revenue_intelligence' => $revenueRun->result ?? [],
                    'replan_context' => is_array(
                        $autopilotRun->request['asset_replan_context'] ?? null,
                    )
                        ? $autopilotRun->request['asset_replan_context']
                        : null,
                ],
            ]);

            $step->forceFill([
                'request' => [
                    ...$checkpoint,
                    'director_run_id' => $run->id,
                    'director_run_checkpointed_at' => now()->toIso8601String(),
                ],
            ])->save();
        }

        $completed = $run->status === 'completed'
            ? $run
            : $director->run($tenant, $run);

        return [
            'director_run_id' => $completed->id,
            'status' => $completed->status,
            'confidence' => $completed->result['confidence'] ?? null,
            'summary' => $completed->result['summary'] ?? null,
        ];
    }

    /** @return array<string,mixed> */
    private function checkDirectorAssets(
        Tenant $tenant,
        SocialAutopilotRun $autopilotRun,
        SocialAutopilotStep $step,
        EvaluateDirectorAssetRequirements $requirements,
    ): array {
        $directorRunId = $this->stepValue(
            $autopilotRun,
            'director',
            'director_run_id',
        );

        $directorRun = SmmDirectorRun::query()
            ->where('tenant_id', $tenant->id)
            ->whereKey($directorRunId)
            ->where('status', 'completed')
            ->first();

        if (! $directorRun) {
            throw new RuntimeException(
                'Autopilot Director run is unavailable for the asset check.',
            );
        }

        return $requirements->evaluate(
            $tenant,
            $autopilotRun,
            $step,
            $directorRun,
        );
    }

    /** @param array<string,mixed> $resolved @return array<string,mixed> */
    private function runCampaign(
        Tenant $tenant,
        SocialAutopilotRun $autopilotRun,
        array $resolved,
        PlanTenantSocialCampaign $planner,
    ): array {
        if (($resolved['stages']['campaign_planner'] ?? false) !== true) {
            return [
                '_step_status' => 'skipped',
                'reason' => 'Campaign Planner is disabled; Creator will use Director recommendations.',
            ];
        }

        $directorRunId = $this->stepValue(
            $autopilotRun,
            'director',
            'director_run_id',
        );

        $plan = SocialCampaignPlan::query()
            ->where('tenant_id', $tenant->id)
            ->where('smm_director_run_id', $directorRunId)
            ->where('status', 'active')
            ->latest('id')
            ->first()
            ?? $planner->plan($tenant, $directorRunId);

        if ((int) $plan->smm_director_run_id !== $directorRunId) {
            throw new RuntimeException(
                'Campaign Planner selected a Director run outside this Autopilot run.',
            );
        }

        return [
            'campaign_plan_id' => $plan->id,
            'campaign_uuid' => $plan->uuid,
            'name' => $plan->name,
            'confidence' => $plan->confidence,
            'items' => $plan->items()->count(),
        ];
    }

    /** @param array<string,mixed> $resolved @return array<string,mixed> */
    private function runCreatorCritic(
        Tenant $tenant,
        SocialAutopilotRun $autopilotRun,
        SocialAutopilotStep $step,
        array $resolved,
        RunCreatorCriticPipeline $pipeline,
    ): array {
        if (($resolved['stages']['creator'] ?? false) !== true
            || ($resolved['stages']['critic'] ?? false) !== true) {
            throw new RuntimeException('Creator and Critic must both be enabled for Autopilot.');
        }

        $directorRunId = $this->stepValue(
            $autopilotRun,
            'director',
            'director_run_id',
        );

        $directorRun = SmmDirectorRun::query()
            ->where('tenant_id', $tenant->id)
            ->whereKey($directorRunId)
            ->where('status', 'completed')
            ->first();

        if (! $directorRun) {
            throw new RuntimeException('Autopilot Director run is unavailable.');
        }

        $checkpoint = is_array($step->request)
            ? $step->request
            : [];
        $generationRunId = is_numeric($checkpoint['generation_run_id'] ?? null)
            ? (int) $checkpoint['generation_run_id']
            : null;

        $generation = $generationRunId
            ? SocialContentGenerationRun::query()
                ->where('tenant_id', $tenant->id)
                ->where('smm_director_run_id', $directorRun->id)
                ->whereKey($generationRunId)
                ->first()
            : null;

        if (! $generation) {
            $generation = SocialContentGenerationRun::query()->create([
                'tenant_id' => $tenant->id,
                'smm_director_run_id' => $directorRun->id,
                'status' => 'queued',
                'request' => [
                    'trigger' => 'autopilot',
                    'autopilot_run_id' => $autopilotRun->id,
                    'autopilot_run_uuid' => $autopilotRun->uuid,
                    'creator_model' => (string) config('social.openai.creator.model', 'gpt-5.6'),
                    'critic_model' => (string) config('social.openai.critic.model', 'gpt-5.6'),
                ],
            ]);

            $step->forceFill([
                'request' => [
                    ...$checkpoint,
                    'generation_run_id' => $generation->id,
                    'generation_run_checkpointed_at' => now()->toIso8601String(),
                ],
            ])->save();
        }

        $completed = $generation->status === 'completed'
            ? $generation
            : $pipeline->run($tenant, $directorRun, $generation);

        return [
            'generation_run_id' => $completed->id,
            'result' => $completed->result ?? [],
        ];
    }

    /** @return array<string,mixed> */
    private function runCalendar(
        Tenant $tenant,
        SocialAutopilotRun $autopilotRun,
        array $resolved,
        PlanTenantContentCalendar $planner,
    ): array {
        if (($resolved['stages']['calendar'] ?? false) !== true) {
            throw new RuntimeException('Calendar Planner is disabled for this tenant.');
        }
        $expectedDirector = $this->stepValue(
            $autopilotRun,
            'director',
            'director_run_id',
        );
        $expectedGeneration = $this->stepValue(
            $autopilotRun,
            'creator_critic',
            'generation_run_id',
        );

        $plan = SocialContentCalendarPlan::query()
            ->where('tenant_id', $tenant->id)
            ->where('smm_director_run_id', $expectedDirector)
            ->where('generation_run_id', $expectedGeneration)
            ->where('status', 'active')
            ->latest('id')
            ->first()
            ?? $planner->plan(
                $tenant,
                true,
                $expectedDirector,
                $expectedGeneration,
            );

        if ((int) $plan->smm_director_run_id !== $expectedDirector
            || (int) $plan->generation_run_id !== $expectedGeneration) {
            throw new RuntimeException(
                'Calendar Planner selected state outside this Autopilot run.',
            );
        }

        return [
            'calendar_plan_id' => $plan->id,
            'planned_items' => $plan->planned_items,
            'confidence' => $plan->confidence,
            'starts_on' => $plan->starts_on?->toDateString(),
            'ends_on' => $plan->ends_on?->toDateString(),
        ];
    }

    /** @param array<string,mixed> $resolved @return array<string,mixed> */
    private function runVisuals(
        Tenant $tenant,
        SocialAutopilotRun $autopilotRun,
        SocialAutopilotStep $step,
        array $resolved,
        RunVisualAssetPipeline $pipeline,
    ): array {
        if (($resolved['stages']['visual_creator'] ?? false) !== true
            || ($resolved['stages']['visual_critic'] ?? false) !== true) {
            throw new RuntimeException(
                'Visual Creator and Visual Critic must both be enabled for Autopilot.',
            );
        }

        $calendarPlanId = $this->stepValue(
            $autopilotRun,
            'calendar',
            'calendar_plan_id',
        );

        $plan = SocialContentCalendarPlan::query()
            ->where('tenant_id', $tenant->id)
            ->whereKey($calendarPlanId)
            ->where('status', 'active')
            ->first();

        if (! $plan) {
            throw new RuntimeException('Autopilot calendar plan is unavailable.');
        }

        $checkpoint = is_array($step->request)
            ? $step->request
            : [];
        $visualRunId = is_numeric($checkpoint['visual_generation_run_id'] ?? null)
            ? (int) $checkpoint['visual_generation_run_id']
            : null;

        $visualRun = $visualRunId
            ? SocialVisualGenerationRun::query()
                ->where('tenant_id', $tenant->id)
                ->where('calendar_plan_id', $plan->id)
                ->whereKey($visualRunId)
                ->first()
            : null;

        if (! $visualRun) {
            $settings = $tenant->settings()->first();
            $allowAiImages =
                $settings?->allow_ai_images !== false;
            $allowAiStoryImages =
                $allowAiImages
                && $settings?->allow_ai_story_images === true;
            $configuredStoryMode = (string) (
                $settings?->story_visual_mode
                ?? 'smart_real_media'
            );
            $storyVisualMode = $allowAiStoryImages
                && in_array(
                    $configuredStoryMode,
                    ['ai_enhance', 'ai_full_creative'],
                    true,
                )
                    ? $configuredStoryMode
                    : 'smart_real_media';

            $visualRun = SocialVisualGenerationRun::query()->create([
                'tenant_id' => $tenant->id,
                'calendar_plan_id' => $plan->id,
                'status' => 'queued',
                'request' => [
                    'trigger' => 'autopilot',
                    'autopilot_run_id' => $autopilotRun->id,
                    'autopilot_run_uuid' => $autopilotRun->uuid,
                    'allow_ai_images' => $allowAiImages,
                    'allow_ai_story_images' => $allowAiStoryImages,
                    'story_visual_mode' => $storyVisualMode,
                    'story_rendering_mode' =>
                        $storyVisualMode === 'ai_full_creative'
                            ? 'ai_full_creative'
                            : 'system',
                    'story_overlay_mode' => 'auto',
                    'image_model' => (string) config(
                        'social.openai.visual.image_model',
                        'gpt-image-2.5-sunburst',
                    ),
                    'reel_planner_model' => (string) config(
                        'social.openai.reels.planner_model',
                        'gpt-5.6',
                    ),
                ],
            ]);

            $step->forceFill([
                'request' => [
                    ...$checkpoint,
                    'visual_generation_run_id' => $visualRun->id,
                    'visual_run_checkpointed_at' => now()->toIso8601String(),
                ],
            ])->save();
        }

        $completed = $visualRun->status === 'completed'
            ? $visualRun
            : $pipeline->run($tenant, $plan, $visualRun);

        return [
            'visual_generation_run_id' => $completed->id,
            'result' => $completed->result ?? [],
        ];
    }

    /** @param array<string,mixed> $resolved @return array<string,mixed> */
    private function runApproval(
        Tenant $tenant,
        SocialAutopilotRun $autopilotRun,
        array $resolved,
        ManageContentApproval $approval,
        ValidateTenantPublishableVisual $visualValidator,
    ): array {
        $mode = (string) $resolved['mode'];

        if (in_array($mode, ['approval', 'autopilot'], true)
            && ($resolved['stages']['approval_gate'] ?? false) !== true) {
            throw new RuntimeException('Approval Gate is disabled for this tenant.');
        }
        $calendarPlanId = $this->stepValue(
            $autopilotRun,
            'calendar',
            'calendar_plan_id',
        );

        $plan = SocialContentCalendarPlan::query()
            ->where('tenant_id', $tenant->id)
            ->whereKey($calendarPlanId)
            ->with(['items.draft', 'items.visualAssets'])
            ->first();

        if (! $plan) {
            throw new RuntimeException('Autopilot calendar plan is unavailable for approval.');
        }

        if ($mode === 'draft') {
            return [
                '_step_status' => 'skipped',
                'reason' => 'Draft mode stops before approval.',
                'items' => $plan->items->count(),
            ];
        }

        if ($mode === 'approval') {
            $readyForHuman = $plan->items->filter(function ($item) use (
                $tenant,
                $visualValidator,
            ): bool {
                $draft = $item->draft;

                if (! $draft || $draft->status !== 'approved') {
                    return false;
                }

                $representativePurpose = match ($draft->content_type) {
                    'photo' => 'post_image',
                    'story' => 'story_image',
                    'story_video' => 'story_video',
                    'reel' => 'reel',
                    'carousel' => 'carousel_cover',
                    default => null,
                };

                if ($representativePurpose === null) {
                    return false;
                }

                $candidates = $item->visualAssets
                    ->where('social_content_draft_id', $draft->id)
                    ->where('status', 'approved')
                    ->where('purpose', $representativePurpose)
                    ->sortByDesc('version');

                foreach ($candidates as $visual) {
                    try {
                        $visualValidator->validate(
                            $tenant,
                            $item,
                            $draft,
                            $visual,
                        );

                        return true;
                    } catch (RuntimeException) {
                        // Keep checking older approved representatives.
                    }
                }

                return false;
            })->count();

            return [
                'state' => 'waiting_for_human_approval',
                'ready_for_human_approval' => $readyForHuman,
                'items' => $plan->items->count(),
            ];
        }

        if ($mode !== 'autopilot') {
            return [
                '_step_status' => 'skipped',
                'reason' => 'Current tenant mode does not permit automatic approval.',
            ];
        }

        $approved = 0;
        $alreadyApproved = 0;
        $unsupported = 0;
        $missingAsset = 0;

        foreach ($plan->items as $item) {
            $draft = $item->draft;

            if (! $draft || $draft->status !== 'approved') {
                continue;
            }

            if (! in_array($draft->content_type, ['photo', 'story', 'story_video', 'reel', 'carousel'], true)) {
                $unsupported++;
                continue;
            }

            if ($item->isReadyToPublish()) {
                $alreadyApproved++;
                continue;
            }

            $representativePurpose = match ($draft->content_type) {
                'story' => 'story_image',
                'story_video' => 'story_video',
                'reel' => 'reel',
                'carousel' => 'carousel_cover',
                default => 'post_image',
            };

            /** @var SocialVisualAsset|null $visual */
            $visual = $item->visualAssets
                ->where('social_content_draft_id', $draft->id)
                ->where('status', 'approved')
                ->where('purpose', $representativePurpose)
                ->sortByDesc('version')
                ->first();

            if (! $visual) {
                $missingAsset++;
                continue;
            }

            $approval->approveAutomatically(
                $tenant,
                $item,
                (int) $draft->id,
                (int) $visual->id,
                'Approved by the Autopilot orchestration run '.$autopilotRun->uuid.'.',
            );

            $approved++;
        }

        return [
            'state' => 'auto_approved',
            'approved' => $approved,
            'already_approved' => $alreadyApproved,
            'unsupported_content' => $unsupported,
            'missing_approved_visual' => $missingAsset,
        ];
    }

    /** @param array<string,mixed> $resolved @return array<string,mixed> */
    private function publisherReady(
        Tenant $tenant,
        SocialAutopilotRun $autopilotRun,
        array $resolved,
    ): array {
        if ((string) $resolved['mode'] !== 'autopilot') {
            return [
                '_step_status' => 'skipped',
                'reason' => (string) $resolved['mode'] === 'approval'
                    ? 'Human approval is required before publishing.'
                    : 'Current mode does not automatically publish.',
            ];
        }

        $calendarPlanId = $this->stepValue(
            $autopilotRun,
            'calendar',
            'calendar_plan_id',
        );

        $plan = SocialContentCalendarPlan::query()
            ->where('tenant_id', $tenant->id)
            ->whereKey($calendarPlanId)
            ->with(['items.lockedDraft', 'items.lockedVisualAsset'])
            ->first();

        if (! $plan) {
            throw new RuntimeException('Autopilot calendar plan is unavailable for publishing.');
        }

        $ready = $plan->items->filter(
            static fn ($item): bool => $item->isReadyToPublish()
                && in_array($item->lockedDraft?->content_type, ['photo', 'story', 'story_video', 'reel', 'carousel'], true)
        );

        return [
            'automatic_publishing_allowed' =>
                $resolved['automatic_publishing_allowed'] === true,
            'ready_for_publish_scheduler' => $ready->count(),
            'due_now' => $ready->filter(
                static fn ($item): bool =>
                    $item->planned_for !== null
                    && $item->planned_for->lessThanOrEqualTo(now())
            )->count(),
            'future' => $ready->filter(
                static fn ($item): bool =>
                    $item->planned_for !== null
                    && $item->planned_for->isFuture()
            )->count(),
            'publisher_schedule' => 'social:publish-due every minute',
            'blocked_by_publishing_switch' =>
                $resolved['automatic_publishing_allowed'] !== true,
        ];
    }

    private function stepValue(
        SocialAutopilotRun $run,
        string $stage,
        string $key,
    ): int {
        $step = SocialAutopilotStep::query()
            ->where('social_autopilot_run_id', $run->id)
            ->where('stage', $stage)
            ->first();

        $result = $step && is_array($step->result)
            ? $step->result
            : [];
        $value = $result[$key] ?? null;

        if (! is_numeric($value) || (int) $value <= 0) {
            throw new RuntimeException(
                "Autopilot stage {$stage} did not produce {$key}.",
            );
        }

        return (int) $value;
    }

    private function completeRun(SocialAutopilotRun $run): void
    {
        $steps = $run->steps()
            ->get()
            ->mapWithKeys(static fn (SocialAutopilotStep $step): array => [
                $step->stage => [
                    'status' => $step->status,
                    'result' => $step->result ?? [],
                ],
            ])
            ->all();

        $run->forceFill([
            'status' => 'completed',
            'result' => [
                'mode' => $run->mode,
                'steps' => $steps,
            ],
            'completed_at' => now(),
            'error' => null,
        ])->save();
    }

    private function failRun(
        SocialAutopilotRun $run,
        string $message,
    ): void {
        $run->forceFill([
            'status' => 'failed',
            'error' => mb_substr($message, 0, 4000),
            'completed_at' => now(),
        ])->save();
    }

    public function failed(?Throwable $exception): void
    {
        $run = SocialAutopilotRun::query()
            ->where('tenant_id', $this->tenantId)
            ->whereKey($this->runId)
            ->first();

        if (! $run || in_array($run->status, ['completed', 'failed', 'cancelled'], true)) {
            return;
        }

        $message = mb_substr(
            $exception?->getMessage() ?? 'Autopilot stage job failed unexpectedly.',
            0,
            4000,
        );

        SocialAutopilotStep::query()
            ->where('social_autopilot_run_id', $run->id)
            ->where('status', 'running')
            ->update([
                'status' => 'failed',
                'error' => $message,
                'completed_at' => now(),
            ]);

        $this->failRun($run, $message);
    }
}
