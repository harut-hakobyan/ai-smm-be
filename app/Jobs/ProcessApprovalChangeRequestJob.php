<?php
declare(strict_types=1);

namespace App\Jobs;

use App\Models\SocialContentApprovalEvent;
use App\Models\SocialContentCalendarItem;
use App\Models\SocialContentCalendarPlan;
use App\Models\SocialContentDraft;
use App\Models\SocialVisualAsset;
use App\Models\SocialVisualGenerationRun;
use App\Models\Tenant;
use App\Services\Social\ReuseApprovalVisualBundle;
use App\Services\Social\ReviseApprovalContentDraft;
use App\Services\Social\ReviseTenantContentDraft;
use App\Services\Social\ReviewTenantContentDraft;
use App\Services\Social\RouteApprovalFeedback;
use App\Services\Social\RunVisualAssetPipeline;
use App\Services\Social\TrackAgentActivity;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use RuntimeException;
use Throwable;

final class ProcessApprovalChangeRequestJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 1150;

    public function __construct(
        public readonly int $tenantId,
        public readonly int $calendarItemId,
        public readonly int $approvalEventId,
    ) {}

    public function middleware(): array
    {
        return [
            (new WithoutOverlapping(
                'approval-revision-item-'.$this->calendarItemId,
            ))->expireAfter(1200),
        ];
    }

    public function handle(
        RouteApprovalFeedback $router,
        ReviseApprovalContentDraft $humanRevision,
        ReviewTenantContentDraft $critic,
        ReviseTenantContentDraft $criticRevision,
        ReuseApprovalVisualBundle $visualReuse,
        RunVisualAssetPipeline $visualPipeline,
        TrackAgentActivity $activity,
    ): void {
        $tenant = Tenant::query()->find($this->tenantId);
        $event = SocialContentApprovalEvent::query()
            ->where('tenant_id', $this->tenantId)
            ->whereKey($this->approvalEventId)
            ->first();
        $item = SocialContentCalendarItem::query()
            ->where('tenant_id', $this->tenantId)
            ->whereKey($this->calendarItemId)
            ->first();

        if (! $tenant || ! $event || ! $item) {
            return;
        }

        $revisionState = is_array($event->snapshot)
            ? ($event->snapshot['revision'] ?? [])
            : [];

        if (($revisionState['status'] ?? null) === 'completed') {
            return;
        }

        if ($item->approval_status !== 'changes_requested') {
            return;
        }

        $feedback = trim((string) $event->comment);
        if ($feedback === '') {
            $this->failRevision(
                $tenant,
                $item,
                $event,
                'Approval feedback is empty.',
                $activity,
            );

            return;
        }

        try {
            $this->setProgress($event, [
                'status' => 'routing',
                'message' => 'Feedback Router is classifying the requested changes.',
                'started_at' => now()->toIso8601String(),
            ]);

            $activity->approvalFeedbackEvent(
                $tenant,
                $item,
                'feedback_router',
                'started',
                'Approval feedback received',
                $feedback,
                ['comment' => $feedback],
            );

            $routing = $router->route($tenant, $item, $feedback);

            $this->setProgress($event, [
                'status' => 'revising',
                'scope' => $routing['scope'],
                'routing' => $routing,
                'message' => $this->routingMessage($routing),
            ]);

            $handoff = match ($routing['scope']) {
                'copy' => 'creator',
                'visual' => 'visual_creator',
                default => 'creator',
            };

            $activity->approvalFeedbackEvent(
                $tenant,
                $item,
                'feedback_router',
                'handoff',
                'Feedback routed',
                $this->routingMessage($routing),
                ['comment' => $feedback],
                ['routing' => $routing],
                ['handoff_to' => $handoff],
            );

            $settings = $tenant->settings()->first();

            if (($routing['requires_ai_image_edit'] ?? false) === true
                && $settings?->allow_ai_images === false) {
                throw new RuntimeException(
                    'The requested visual change requires AI image editing, but AI image edit/generation is disabled for this tenant. Enable it or request a real-media-only change.',
                );
            }

            $item->loadMissing(['draft', 'plan']);
            $oldDraft = $item->draft;

            if (! $oldDraft || $oldDraft->status !== 'approved') {
                throw new RuntimeException(
                    'The current calendar draft is not Critic-approved and cannot be revised from Approval.',
                );
            }

            $activity->approvalFeedbackEvent(
                $tenant,
                $item,
                'creator',
                'started',
                'Creator revision started',
                'Creator is applying the human Approval feedback while preserving business facts.',
                ['feedback' => $feedback, 'routing' => $routing],
            );

            $newDraft = $humanRevision->revise(
                $tenant,
                $oldDraft,
                $feedback,
                $routing,
            );

            $review = $critic->review($tenant, $newDraft);
            $settings = $tenant->settings()->first();
            $maxRevisions = $settings?->critic_auto_mode !== false
                ? 1
                : max(
                    0,
                    min(
                        3,
                        (int) ($settings?->critic_max_revisions ?? 1),
                    ),
                );
            $attempt = 0;

            while ($review->status === 'needs_revision'
                && $attempt < $maxRevisions) {
                $attempt++;
                $newDraft = $criticRevision->revise(
                    $tenant,
                    $newDraft,
                    $review,
                );
                $review = $critic->review($tenant, $newDraft);
            }

            $activity->approvalFeedbackEvent(
                $tenant,
                $item,
                'critic',
                'decision',
                'Critic reviewed the Approval revision',
                sprintf(
                    'Draft v%d scored %d/100 and finished as %s.',
                    (int) $newDraft->version,
                    (int) $review->score,
                    $review->status,
                ),
                ['feedback' => $feedback],
                [
                    'draft_id' => $newDraft->id,
                    'draft_version' => $newDraft->version,
                    'score' => $review->score,
                    'status' => $review->status,
                ],
                [
                    'handoff_to' => in_array(
                        $routing['scope'],
                        ['visual', 'both'],
                        true,
                    ) ? 'visual_creator' : 'approval',
                ],
            );

            if ($review->status !== 'approved') {
                throw new RuntimeException(
                    'The revised copy did not pass Critic. Final status: '.
                    $review->status.'; score: '.$review->score.'/100.',
                );
            }

            $item->forceFill([
                'social_content_draft_id' => $newDraft->id,
            ])->save();
            $item = $item->refresh();

            $visual = in_array(
                $routing['scope'],
                ['visual', 'both'],
                true,
            )
                ? $this->regenerateVisual(
                    $tenant,
                    $item,
                    $routing,
                    $visualPipeline,
                    $activity,
                )
                : $visualReuse->reuse(
                    $tenant,
                    $item,
                    $oldDraft,
                    $newDraft,
                );

            if ($visual->status !== 'approved') {
                throw new RuntimeException(
                    'The revised visual did not reach approved status.',
                );
            }

            $item->refresh();
            if ($item->approval_status !== 'changes_requested') {
                $this->setProgress($event, [
                    'status' => 'failed',
                    'message' => 'Revision stopped because the Approval state changed while agents were working.',
                    'error' => 'The item is no longer in changes_requested state.',
                    'failed_at' => now()->toIso8601String(),
                ]);

                return;
            }

            if ($routing['scope'] === 'copy') {
                $activity->approvalFeedbackEvent(
                    $tenant,
                    $item,
                    'visual_creator',
                    'completed',
                    'Existing visual preserved',
                    'Copy-only feedback reused the exact previously approved visual pixels with no image-generation/edit call.',
                    [],
                    [
                        'visual_asset_id' => $visual->id,
                        'reused_pixels' => true,
                    ],
                    ['handoff_to' => 'approval'],
                );
            }

            $item->forceFill([
                'approval_status' => 'pending',
                'locked_draft_id' => null,
                'locked_visual_asset_id' => null,
                'approved_by_user_id' => null,
                'approved_at' => null,
                'ready_to_publish_at' => null,
            ])->save();

            $this->setProgress($event, [
                'status' => 'completed',
                'message' => 'Revision passed quality checks and returned to Approval.',
                'scope' => $routing['scope'],
                'routing' => $routing,
                'revised_draft_id' => $newDraft->id,
                'revised_draft_version' => $newDraft->version,
                'critic_score' => $review->score,
                'visual_asset_id' => $visual->id,
                'visual_version' => $visual->version,
                'completed_at' => now()->toIso8601String(),
            ]);

            SocialContentApprovalEvent::query()->create([
                'tenant_id' => $tenant->id,
                'calendar_item_id' => $item->id,
                'user_id' => null,
                'action' => 'revision_completed',
                'from_status' => 'changes_requested',
                'to_status' => 'pending',
                'locked_draft_id' => null,
                'locked_visual_asset_id' => null,
                'comment' => 'AI agents completed the requested changes. Review the revised versions before approval.',
                'snapshot' => [
                    'revision' => [
                        'status' => 'completed',
                        'source_approval_event_id' => $event->id,
                        'scope' => $routing['scope'],
                        'routing' => $routing,
                        'draft_id' => $newDraft->id,
                        'draft_version' => $newDraft->version,
                        'critic_score' => $review->score,
                        'visual_asset_id' => $visual->id,
                        'visual_version' => $visual->version,
                    ],
                ],
            ]);

            $activity->approvalFeedbackEvent(
                $tenant,
                $item,
                'approval',
                'handoff',
                'Revision returned to Approval',
                sprintf(
                    'Draft v%d and Visual v%d passed their required checks and are waiting for human approval.',
                    (int) $newDraft->version,
                    (int) $visual->version,
                ),
                [],
                [
                    'draft_id' => $newDraft->id,
                    'visual_asset_id' => $visual->id,
                ],
            );
        } catch (Throwable $exception) {
            report($exception);

            $item->refresh();
            $message = mb_substr($exception->getMessage(), 0, 3000);

            if ($item->approval_status !== 'changes_requested') {
                $this->setProgress($event, [
                    'status' => 'failed',
                    'message' => 'Revision stopped because the Approval state changed while agents were working.',
                    'error' => $message,
                    'failed_at' => now()->toIso8601String(),
                ]);

                return;
            }

            $this->failRevision(
                $tenant,
                $item,
                $event,
                $message,
                $activity,
            );
        }
    }

    /**
     * @param array<string,mixed> $routing
     */
    private function regenerateVisual(
        Tenant $tenant,
        SocialContentCalendarItem $item,
        array $routing,
        RunVisualAssetPipeline $pipeline,
        TrackAgentActivity $activity,
    ): SocialVisualAsset {
        $plan = SocialContentCalendarPlan::query()
            ->where('tenant_id', $tenant->id)
            ->whereKey($item->calendar_plan_id)
            ->where('status', 'active')
            ->first();

        if (! $plan) {
            throw new RuntimeException(
                'The active calendar plan is unavailable for visual revision.',
            );
        }

        $settings = $tenant->settings()->first();
        $allowAiImages = $settings?->allow_ai_images !== false;
        $allowAiStoryImages = $allowAiImages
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

        $run = SocialVisualGenerationRun::query()->create([
            'tenant_id' => $tenant->id,
            'calendar_plan_id' => $plan->id,
            'status' => 'queued',
            'request' => [
                'trigger' => 'approval_feedback',
                'calendar_item_ids' => [$item->id],
                'approval_feedback' => $routing,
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
            ],
        ]);

        $activity->approvalFeedbackEvent(
            $tenant,
            $item,
            'visual_creator',
            'started',
            'Visual revision started',
            'Visual Creator is applying the routed Approval feedback using the tenant visual policy.',
            ['routing' => $routing],
        );

        $completed = $pipeline->run($tenant, $plan, $run);

        if ($completed->status !== 'completed') {
            throw new RuntimeException(
                $completed->error
                    ?: 'Visual revision pipeline did not complete.',
            );
        }

        $item->refresh()->loadMissing('draft');
        $purpose = match ($item->draft?->content_type) {
            'story' => 'story_image',
            'story_video' => 'story_video',
            'reel' => 'reel',
            'carousel' => 'carousel_cover',
            default => 'post_image',
        };

        $visual = SocialVisualAsset::query()
            ->where('tenant_id', $tenant->id)
            ->where('calendar_item_id', $item->id)
            ->where('social_content_draft_id', $item->social_content_draft_id)
            ->where('status', 'approved')
            ->where('purpose', $purpose)
            ->latest('id')
            ->first();

        if (! $visual) {
            throw new RuntimeException(
                'Visual Creator did not produce an approved visual for the revised draft.',
            );
        }

        $summary = is_array($completed->result)
            ? $completed->result
            : [];

        $activity->approvalFeedbackEvent(
            $tenant,
            $item,
            'visual_critic',
            'decision',
            'Visual revision quality check completed',
            sprintf(
                'Visual v%d is approved and ready to return to Approval.',
                (int) $visual->version,
            ),
            [],
            [
                'visual_asset_id' => $visual->id,
                'visual_version' => $visual->version,
                'pipeline_result' => $summary,
            ],
            ['handoff_to' => 'approval'],
        );

        return $visual;
    }

    /**
     * @param array<string,mixed> $changes
     */
    private function setProgress(
        SocialContentApprovalEvent $event,
        array $changes,
    ): void {
        $snapshot = is_array($event->snapshot)
            ? $event->snapshot
            : [];
        $revision = is_array($snapshot['revision'] ?? null)
            ? $snapshot['revision']
            : [];

        $event->forceFill([
            'snapshot' => [
                ...$snapshot,
                'revision' => [
                    ...$revision,
                    ...$changes,
                ],
            ],
        ])->save();

        $event->refresh();
    }

    private function failRevision(
        Tenant $tenant,
        SocialContentCalendarItem $item,
        SocialContentApprovalEvent $event,
        string $message,
        TrackAgentActivity $activity,
    ): void {
        $this->setProgress($event, [
            'status' => 'failed',
            'message' => 'Revision failed safely. The item remains blocked from publishing.',
            'error' => $message,
            'failed_at' => now()->toIso8601String(),
        ]);

        $item->forceFill([
            'approval_status' => 'changes_requested',
            'locked_draft_id' => null,
            'locked_visual_asset_id' => null,
            'approved_by_user_id' => null,
            'approved_at' => null,
            'ready_to_publish_at' => null,
        ])->save();

        $alreadyLogged = SocialContentApprovalEvent::query()
            ->where('tenant_id', $tenant->id)
            ->where('calendar_item_id', $item->id)
            ->where('action', 'revision_failed')
            ->where('snapshot->revision->source_approval_event_id', $event->id)
            ->exists();

        if (! $alreadyLogged) {
            SocialContentApprovalEvent::query()->create([
                'tenant_id' => $tenant->id,
                'calendar_item_id' => $item->id,
                'user_id' => null,
                'action' => 'revision_failed',
                'from_status' => 'changes_requested',
                'to_status' => 'changes_requested',
                'locked_draft_id' => null,
                'locked_visual_asset_id' => null,
                'comment' => $message,
                'snapshot' => [
                    'revision' => [
                        'status' => 'failed',
                        'source_approval_event_id' => $event->id,
                        'error' => $message,
                    ],
                ],
            ]);
        }

        $activity->approvalFeedbackEvent(
            $tenant,
            $item,
            'approval',
            'failed',
            'Approval revision blocked',
            $message,
        );
    }

    /**
     * @param array<string,mixed> $routing
     */
    private function routingMessage(array $routing): string
    {
        return match ($routing['scope'] ?? 'both') {
            'copy' =>
                'Feedback Router classified this as copy-only and sent it to Creator, then Critic.',
            'visual' =>
                'Feedback Router classified this as visual-only and sent it to Visual Creator after draft-context validation.',
            default =>
                'Feedback Router classified this as copy + visual and sent it through Creator/Critic, then Visual Creator/Visual Critic.',
        };
    }

    public function failed(?Throwable $exception): void
    {
        $tenant = Tenant::query()->find($this->tenantId);
        $item = SocialContentCalendarItem::query()
            ->where('tenant_id', $this->tenantId)
            ->find($this->calendarItemId);
        $event = SocialContentApprovalEvent::query()
            ->where('tenant_id', $this->tenantId)
            ->find($this->approvalEventId);

        if (! $tenant || ! $item || ! $event) {
            return;
        }

        $message = mb_substr(
            $exception?->getMessage()
                ?? 'Approval revision queue job failed.',
            0,
            3000,
        );

        $snapshot = is_array($event->snapshot)
            ? $event->snapshot
            : [];
        $revision = is_array($snapshot['revision'] ?? null)
            ? $snapshot['revision']
            : [];

        $event->forceFill([
            'snapshot' => [
                ...$snapshot,
                'revision' => [
                    ...$revision,
                    'status' => 'failed',
                    'message' => 'Revision failed safely. The item remains blocked from publishing.',
                    'error' => $message,
                    'failed_at' => now()->toIso8601String(),
                ],
            ],
        ])->save();

        $item->forceFill([
            'approval_status' => 'changes_requested',
            'ready_to_publish_at' => null,
        ])->save();
    }
}
