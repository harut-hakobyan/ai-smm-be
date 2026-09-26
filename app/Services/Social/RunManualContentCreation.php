<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SmmDirectorRun;
use App\Models\SocialContentCalendarItem;
use App\Models\SocialContentCalendarPlan;
use App\Models\SocialContentGenerationRun;
use App\Models\SocialVisualAsset;
use App\Models\SocialVisualGenerationRun;
use App\Models\Tenant;
use Carbon\CarbonImmutable;
use RuntimeException;

final class RunManualContentCreation
{
    public function __construct(
        private readonly RunCreatorCriticPipeline $contentPipeline,
        private readonly RunVisualAssetPipeline $visualPipeline,
        private readonly ValidateTenantPublishableVisual $visualValidator,
        private readonly ManageContentApproval $approval,
        private readonly ResolveTenantSmmCapabilities $capabilities,
    ) {}

    public function run(
        Tenant $tenant,
        SmmDirectorRun $directorRun,
        SocialContentGenerationRun $generationRun,
    ): SocialContentGenerationRun {
        $this->contentPipeline->run($tenant, $directorRun, $generationRun);

        $generationRun->refresh()->forceFill([
            'status' => 'running',
            'completed_at' => null,
        ])->save();

        $draft = $generationRun->drafts()
            ->latest('id')
            ->first();

        if (! $draft) {
            throw new RuntimeException('Manual Creator did not produce a content draft.');
        }

        if ($draft->status !== 'approved') {
            return $this->finish($generationRun, [
                'status' => 'content_review_blocked',
                'draft_id' => $draft->id,
                'content_type' => $draft->content_type,
                'draft_status' => $draft->status,
            ]);
        }

        $request = is_array($generationRun->request)
            ? $generationRun->request
            : [];
        $action = in_array(
            $request['post_generation_action'] ?? null,
            ['draft', 'approval', 'schedule'],
            true,
        )
            ? (string) $request['post_generation_action']
            : 'draft';

        $plan = $this->activePlan($tenant, $directorRun, $generationRun);
        $plannedFor = $this->plannedFor($tenant, $plan, $request);
        $sequence = (int) $plan->items()->max('sequence') + 1;

        $item = SocialContentCalendarItem::query()->create([
            'tenant_id' => $tenant->id,
            'calendar_plan_id' => $plan->id,
            'social_content_draft_id' => $draft->id,
            'sequence' => max(1, $sequence),
            'planned_for' => $plannedFor,
            'status' => 'suggested',
            'approval_status' => 'pending',
            'slot_source' => 'manual',
            'slot_confidence' => 'high',
            'rationale' => 'Created manually with the Autopilot-quality Creator/Critic pipeline.',
            'evidence' => [
                'trigger' => 'manual_create',
                'generation_run_id' => $generationRun->id,
                'generation_mode' => $request['generation_mode'] ?? 'autopilot_like',
                'requested_topic' => $request['manual_direction']['topic'] ?? null,
                'requested_goal' => $request['manual_direction']['goal'] ?? null,
            ],
        ]);

        $localDate = $plannedFor->setTimezone($tenant->timezone)->toDateString();
        $startsOn = $plan->starts_on?->toDateString() ?? $localDate;
        $endsOn = $plan->ends_on?->toDateString() ?? $localDate;

        $plan->forceFill([
            'starts_on' => min($startsOn, $localDate),
            'ends_on' => max($endsOn, $localDate),
            'planned_items' => $plan->items()->count(),
        ])->save();

        $visualRun = SocialVisualGenerationRun::query()->create([
            'tenant_id' => $tenant->id,
            'calendar_plan_id' => $plan->id,
            'status' => 'queued',
            'request' => [
                'trigger' => 'manual_create',
                'generation_run_id' => $generationRun->id,
                'calendar_item_ids' => [$item->id],
                'requested_content_type' => $draft->content_type,
                'story_overlay_mode' => $draft->content_type === 'story'
                    ? (string) ($request['story_overlay_mode'] ?? 'auto')
                    : 'none',
                'story_rendering_mode' => $draft->content_type === 'story'
                    ? (string) ($request['story_rendering_mode'] ?? 'system')
                    : 'system',
                'allow_ai_images' => (bool) (
                    $request['allow_ai_images'] ?? true
                ),
                'allow_ai_story_images' => (bool) (
                    $request['allow_ai_story_images'] ?? false
                ),
                'story_visual_mode' =>
                    (string) (
                        $request['story_visual_mode']
                        ?? 'smart_real_media'
                    ),
                'image_generation_provider' =>
                    (string) ($request['image_generation_provider'] ?? 'openai'),
                'image_generation_model' =>
                    (string) (
                        $request['image_generation_model']
                        ?? config(
                            'social.openai.visual.image_model',
                            'gpt-image-2.5-sunburst',
                        )
                    ),
            ],
        ]);

        $this->visualPipeline->run($tenant, $plan->refresh(), $visualRun);

        $visual = $this->publishableVisual($tenant, $item, $draft->id);

        if (! $visual) {
            return $this->finish($generationRun, [
                'status' => 'visual_review_blocked',
                'draft_id' => $draft->id,
                'content_type' => $draft->content_type,
                'calendar_plan_id' => $plan->id,
                'calendar_item_id' => $item->id,
                'visual_generation_run_id' => $visualRun->id,
                'approval_status' => 'pending',
                'planned_for' => $plannedFor->toIso8601String(),
            ]);
        }

        $resolved = $this->capabilities->resolve($tenant);

        if ($action === 'schedule'
            && ($resolved['automatic_approval_allowed'] ?? false) === true) {
            $item = $this->approval->approveAutomatically(
                $tenant,
                $item,
                (int) $draft->id,
                (int) $visual->id,
                'Scheduled from Manual Create using the tenant auto-publish approval policy.',
            );
        } else {
            $item->refresh();
        }

        $status = match (true) {
            $item->approval_status === 'approved' => 'scheduled',
            $action === 'approval' => 'awaiting_approval',
            $action === 'schedule' => 'scheduled_awaiting_approval',
            default => 'draft_ready',
        };

        return $this->finish($generationRun, [
            'status' => $status,
            'draft_id' => $draft->id,
            'draft_group_uuid' => $draft->draft_group_uuid,
            'content_type' => $draft->content_type,
            'calendar_plan_id' => $plan->id,
            'calendar_item_id' => $item->id,
            'visual_generation_run_id' => $visualRun->id,
            'visual_asset_id' => $visual->id,
            'visual_purpose' => $visual->purpose,
            'story_overlay_mode' => $draft->content_type === 'story'
                ? (string) ($request['story_overlay_mode'] ?? 'auto')
                : 'none',
            'story_rendering_mode' => $draft->content_type === 'story'
                ? (string) ($request['story_rendering_mode'] ?? 'system')
                : 'system',
            'allow_ai_story_images' => $draft->content_type === 'story'
                && (bool) ($request['allow_ai_story_images'] ?? false),
            'story_visual_mode' => $draft->content_type === 'story'
                ? (string) (
                    $request['story_visual_mode']
                    ?? 'smart_real_media'
                )
                : null,
            'image_generation_provider' =>
                $visual->metadata['image_generation_provider']
                    ?? ($request['image_generation_provider'] ?? 'openai'),
            'image_generation_model' =>
                $visual->metadata['image_generation_model']
                    ?? ($request['image_generation_model'] ?? $visual->model),
            'final_render_provider' =>
                $visual->metadata['final_render_provider'] ?? 'local_renderer',
            'overlay_rendered' => (bool) (($visual->metadata['overlay_rendered'] ?? false)),
            'overlay_template' => is_array($visual->metadata['overlay_plan'] ?? null)
                ? ($visual->metadata['overlay_plan']['template'] ?? null)
                : null,
            'approval_status' => $item->approval_status,
            'post_generation_action' => $action,
            'planned_for' => $plannedFor->toIso8601String(),
            'automatic_publishing_allowed' =>
                ($resolved['automatic_publishing_allowed'] ?? false) === true,
        ]);
    }

    private function activePlan(
        Tenant $tenant,
        SmmDirectorRun $directorRun,
        SocialContentGenerationRun $generationRun,
    ): SocialContentCalendarPlan {
        $active = SocialContentCalendarPlan::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'active')
            ->latest('id')
            ->first();

        if ($active) {
            return $active;
        }

        $today = CarbonImmutable::now($tenant->timezone)->startOfDay();

        return SocialContentCalendarPlan::query()->create([
            'tenant_id' => $tenant->id,
            'smm_director_run_id' => $directorRun->id,
            'generation_run_id' => $generationRun->id,
            'status' => 'active',
            'timezone' => $tenant->timezone,
            'starts_on' => $today->toDateString(),
            'ends_on' => $today->addDays(7)->toDateString(),
            'recommended_posts_per_week' => 3,
            'planned_items' => 0,
            'confidence' => 'high',
            'rationale' => 'Manual content workspace created for owner/admin initiated content.',
            'evidence' => ['trigger' => 'manual_create'],
            'planning_snapshot' => ['manual' => true],
            'planned_at' => now(),
        ]);
    }

    /** @param array<string,mixed> $request */
    private function plannedFor(
        Tenant $tenant,
        SocialContentCalendarPlan $plan,
        array $request,
    ): CarbonImmutable {
        $requested = $request['scheduled_for'] ?? null;

        $candidate = is_string($requested) && trim($requested) !== ''
            ? CarbonImmutable::parse($requested, $tenant->timezone)
            : CarbonImmutable::now($tenant->timezone)
                ->addDay()
                ->startOfHour()
                ->setTime(18, 0);

        if ($candidate->lessThanOrEqualTo(CarbonImmutable::now($tenant->timezone))) {
            $candidate = CarbonImmutable::now($tenant->timezone)->addHours(2);
        }

        while (SocialContentCalendarItem::query()
            ->where('calendar_plan_id', $plan->id)
            ->where('planned_for', $candidate)
            ->exists()) {
            $candidate = $candidate->addMinutes(5);
        }

        return $candidate;
    }

    private function publishableVisual(
        Tenant $tenant,
        SocialContentCalendarItem $item,
        int $draftId,
    ): ?SocialVisualAsset {
        $draft = $item->draft()->whereKey($draftId)->first();

        if (! $draft) {
            return null;
        }

        $assets = SocialVisualAsset::query()
            ->where('tenant_id', $tenant->id)
            ->where('calendar_item_id', $item->id)
            ->where('social_content_draft_id', $draftId)
            ->where('status', 'approved')
            ->latest('version')
            ->latest('id')
            ->get();

        foreach ($assets as $asset) {
            try {
                $this->visualValidator->validate($tenant, $item, $draft, $asset);

                return $asset;
            } catch (RuntimeException) {
                // Try the next approved representative asset.
            }
        }

        return null;
    }

    /** @param array<string,mixed> $manual */
    private function finish(
        SocialContentGenerationRun $generationRun,
        array $manual,
    ): SocialContentGenerationRun {
        $result = is_array($generationRun->result)
            ? $generationRun->result
            : [];
        $result['manual_content'] = $manual;

        $generationRun->forceFill([
            'status' => 'completed',
            'result' => $result,
            'error' => null,
            'completed_at' => now(),
        ])->save();

        return $generationRun->refresh();
    }
}
