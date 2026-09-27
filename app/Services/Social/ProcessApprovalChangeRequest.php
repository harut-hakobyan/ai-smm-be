<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialAutopilotRun;
use App\Models\SocialAutopilotStep;
use App\Models\SocialContentApprovalEvent;
use App\Models\SocialContentCalendarItem;
use App\Models\SocialContentDraft;
use App\Models\SocialVisualAsset;
use App\Models\SocialVisualGenerationRun;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

final class ProcessApprovalChangeRequest
{
    public function __construct(
        private readonly RouteApprovalFeedback $router,
        private readonly ReviseTenantContentFromApprovalFeedback $feedbackRevision,
        private readonly ReviewTenantContentDraft $critic,
        private readonly RebindApprovedVisualsToDraft $visualRebinder,
        private readonly RunVisualAssetPipeline $visualPipeline,
        private readonly TrackAgentActivity $activity,
    ) {}

    public function process(
        Tenant $tenant,
        SocialContentApprovalEvent $event,
    ): void {
        $item = SocialContentCalendarItem::query()
            ->where('tenant_id', $tenant->id)
            ->whereKey($event->calendar_item_id)
            ->with(['plan', 'draft.review', 'visualAssets.review'])
            ->first();

        if (! $item || $item->approval_status !== 'changes_requested') {
            return;
        }

        $latestRequest = SocialContentApprovalEvent::query()
            ->where('tenant_id', $tenant->id)
            ->where('calendar_item_id', $item->id)
            ->where('action', 'changes_requested')
            ->latest('id')
            ->first();

        if (! $latestRequest || $latestRequest->id !== $event->id) {
            $this->updateRevision($event, [
                'status' => 'superseded',
                'message' => 'A newer change request replaced this one.',
                'completed_at' => now()->toIso8601String(),
            ]);

            return;
        }

        $originalDraft = $item->draft;

        if (! $originalDraft || $originalDraft->status !== 'approved') {
            $this->fail(
                $tenant,
                $item,
                $event,
                'The current calendar draft is not Critic-approved and cannot be revised from Approval feedback.',
            );

            return;
        }

        [$run, $approvalStep] = $this->commandContext($tenant, $item);

        try {
            $this->updateRevision($event, [
                'status' => 'routing',
                'started_at' => now()->toIso8601String(),
                'message' => 'Feedback Router is classifying the requested changes.',
            ]);

            $this->record(
                $tenant,
                $run,
                $approvalStep,
                'approval',
                'handoff',
                'Approval requested changes',
                (string) $event->comment,
                ['handoff_to' => 'feedback_router'],
            );

            $route = $this->router->route(
                $tenant,
                $item,
                (string) $event->comment,
            );

            $this->updateRevision($event, [
                'status' => 'routed',
                'scope' => $route['scope'],
                'routing' => $route,
                'message' => $route['summary'],
            ]);

            $handoff = $route['scope'] === 'copy'
                ? 'creator'
                : ($route['scope'] === 'visual'
                    ? 'visual_creator'
                    : 'creator');

            $this->record(
                $tenant,
                $run,
                $approvalStep,
                'feedback_router',
                'decision',
                'Approval feedback routed',
                sprintf(
                    'Classified as %s feedback: %s',
                    $route['scope'],
                    $route['summary'],
                ),
                ['handoff_to' => $handoff],
                [
                    'scope' => $route['scope'],
                    'confidence' => $route['confidence'],
                    'requires_ai_image_edit' => $route['requires_ai_image_edit'],
                    'replace_source' => $route['replace_source'],
                ],
            );

            $settings = $tenant->settings()->first();

            if (in_array($route['scope'], ['visual', 'both'], true)
                && $route['requires_ai_image_edit'] === true
                && $settings?->allow_ai_images === false) {
                throw new RuntimeException(
                    'This requested visual change requires AI image editing, but Visual Creator AI image edits are disabled. Enable “Allow AI edit / generate images” or request a real-media-only visual change.',
                );
            }

            $this->updateRevision($event, [
                'status' => 'revising_content',
                'message' => $route['scope'] === 'visual'
                    ? 'Creator is revising only the visual brief; copy will remain unchanged.'
                    : 'Creator is applying the requested copy changes.',
            ]);

            $candidate = $this->feedbackRevision->revise(
                $tenant,
                $originalDraft,
                $event,
                $route,
            );

            $this->record(
                $tenant,
                $run,
                $approvalStep,
                'creator',
                'completed',
                'Creator produced Approval revision',
                sprintf(
                    'Created draft v%d from human Approval feedback.',
                    (int) $candidate->version,
                ),
                ['handoff_to' => 'critic'],
                [
                    'draft_id' => $candidate->id,
                    'version' => $candidate->version,
                    'scope' => $route['scope'],
                ],
            );

            $this->updateRevision($event, [
                'status' => 'critic_review',
                'revised_draft_id' => $candidate->id,
                'revised_draft_version' => $candidate->version,
                'message' => 'Critic is reviewing the revised draft.',
            ]);

            $review = $this->critic->review($tenant, $candidate);
            $latest = $candidate->refresh();
            $maxRevisions = $settings?->critic_auto_mode !== false
                ? 1
                : max(0, min(3, (int) ($settings?->critic_max_revisions ?? 1)));
            $attempt = 0;

            while ($review->status === 'needs_revision'
                && $attempt < $maxRevisions) {
                $attempt++;

                $criticNotes = trim(implode(' ', array_filter([
                    $review->rationale,
                    implode(' ', $review->issues ?? []),
                    implode(' ', $review->suggestions ?? []),
                ])));

                $scopedRoute = [
                    ...$route,
                    'copy_instructions' => trim(
                        $route['copy_instructions'].' '.$criticNotes,
                    ),
                    'visual_instructions' => trim(
                        $route['visual_instructions'].' '.$criticNotes,
                    ),
                ];

                $latest = $this->feedbackRevision->revise(
                    $tenant,
                    $latest,
                    $event,
                    $scopedRoute,
                );
                $review = $this->critic->review($tenant, $latest);
                $latest = $latest->refresh();
            }

            if ($latest->status !== 'approved') {
                throw new RuntimeException(
                    sprintf(
                        'The revised draft did not pass Critic. Final status: %s; score: %d.',
                        $latest->status,
                        (int) $review->score,
                    ),
                );
            }

            $this->record(
                $tenant,
                $run,
                $approvalStep,
                'critic',
                'decision',
                'Critic approved Approval revision',
                sprintf(
                    'Draft v%d passed Critic with %d/100.',
                    (int) $latest->version,
                    (int) $review->score,
                ),
                [
                    'handoff_to' => $route['scope'] === 'copy'
                        ? 'approval'
                        : 'visual_creator',
                ],
                [
                    'draft_id' => $latest->id,
                    'score' => $review->score,
                    'revision_attempts' => $attempt,
                ],
            );

            $item->forceFill([
                'social_content_draft_id' => $latest->id,
            ])->save();
            $item = $item->refresh()->load(['plan', 'draft.review']);

            if ($route['scope'] === 'copy') {
                $this->updateRevision($event, [
                    'status' => 'reusing_visual',
                    'message' => 'Copy-only change: reusing the exact approved visual without image generation.',
                ]);

                $assets = $this->visualRebinder->rebind(
                    $tenant,
                    $item,
                    $originalDraft,
                    $latest,
                );

                $this->record(
                    $tenant,
                    $run,
                    $approvalStep,
                    'visual_creator',
                    'completed',
                    'Approved visual reused unchanged',
                    sprintf(
                        'Rebound %d exact approved visual asset(s) to the revised copy with no image-generation call.',
                        $assets->count(),
                    ),
                    ['handoff_to' => 'approval'],
                    [
                        'image_generation_used' => false,
                        'asset_ids' => $assets->pluck('id')->map('intval')->all(),
                    ],
                );
            } else {
                $this->updateRevision($event, [
                    'status' => 'revising_visual',
                    'message' => 'Visual Creator is producing a new grounded visual version from the human feedback.',
                ]);

                $visualRun = $this->visualRun(
                    $tenant,
                    $item,
                    $originalDraft,
                    $route,
                    $event,
                );

                $completedVisualRun = $this->visualPipeline->run(
                    $tenant,
                    $item->plan,
                    $visualRun,
                );

                $approvedVisual = SocialVisualAsset::query()
                    ->where('tenant_id', $tenant->id)
                    ->where('calendar_item_id', $item->id)
                    ->where('social_content_draft_id', $latest->id)
                    ->where('status', 'approved')
                    ->latest('id')
                    ->first();

                if (! $approvedVisual) {
                    throw new RuntimeException(
                        'Visual revision completed without an approved visual asset.',
                    );
                }

                $this->record(
                    $tenant,
                    $run,
                    $approvalStep,
                    'visual_creator',
                    'completed',
                    'Visual Creator produced Approval revision',
                    sprintf(
                        'Created a new grounded visual version from the human Approval feedback.',
                    ),
                    ['handoff_to' => 'visual_critic'],
                    [
                        'visual_generation_run_id' => $completedVisualRun->id,
                        'visual_asset_id' => $approvedVisual->id,
                    ],
                );

                $this->record(
                    $tenant,
                    $run,
                    $approvalStep,
                    'visual_critic',
                    'decision',
                    'Visual revision approved',
                    'The revised visual passed the visual quality gate and can return to Approval.',
                    ['handoff_to' => 'approval'],
                    [
                        'visual_asset_id' => $approvedVisual->id,
                        'review_score' => $approvedVisual->review()->value('score'),
                    ],
                );
            }

            $this->returnToApproval(
                $tenant,
                $item->refresh(),
                $event,
                $latest,
                $route,
            );

            $this->record(
                $tenant,
                $run,
                $approvalStep,
                'approval',
                'handoff',
                'Revision returned to Approval',
                sprintf(
                    'Draft v%d is ready for human review again.',
                    (int) $latest->version,
                ),
                [],
                [
                    'draft_id' => $latest->id,
                    'scope' => $route['scope'],
                ],
            );
        } catch (Throwable $exception) {
            report($exception);
            $this->fail(
                $tenant,
                $item,
                $event,
                $exception->getMessage(),
                $run,
                $approvalStep,
            );
        }
    }

    /** @param array<string,mixed> $route */
    private function visualRun(
        Tenant $tenant,
        SocialContentCalendarItem $item,
        SocialContentDraft $originalDraft,
        array $route,
        SocialContentApprovalEvent $event,
    ): SocialVisualGenerationRun {
        $settings = $tenant->settings()->first();
        $allowAiImages = $settings?->allow_ai_images !== false;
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

        return SocialVisualGenerationRun::query()->create([
            'tenant_id' => $tenant->id,
            'calendar_plan_id' => $item->calendar_plan_id,
            'status' => 'queued',
            'request' => [
                'trigger' => 'approval_change_request',
                'approval_event_id' => $event->id,
                'calendar_item_ids' => [$item->id],
                'force_regenerate' => true,
                'supersedes_visual_draft_id' => $originalDraft->id,
                'revision_feedback' => [
                    'source' => 'human_approval_feedback',
                    'approval_event_id' => $event->id,
                    'human_feedback' => $event->comment,
                    'scope' => $route['scope'],
                    'visual_instructions' => $route['visual_instructions'],
                    'replace_source' => $route['replace_source'],
                ],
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
    }

    /**
     * @param array<string,mixed> $route
     */
    private function returnToApproval(
        Tenant $tenant,
        SocialContentCalendarItem $item,
        SocialContentApprovalEvent $requestEvent,
        SocialContentDraft $draft,
        array $route,
    ): void {
        DB::transaction(function () use (
            $tenant,
            $item,
            $requestEvent,
            $draft,
            $route,
        ): void {
            $locked = SocialContentCalendarItem::query()
                ->where('tenant_id', $tenant->id)
                ->whereKey($item->id)
                ->lockForUpdate()
                ->firstOrFail();

            $latestRequestId = SocialContentApprovalEvent::query()
                ->where('tenant_id', $tenant->id)
                ->where('calendar_item_id', $item->id)
                ->where('action', 'changes_requested')
                ->max('id');

            if ((int) $latestRequestId !== (int) $requestEvent->id
                || $locked->approval_status !== 'changes_requested') {
                throw new RuntimeException(
                    'A newer Approval decision replaced this revision request.',
                );
            }

            $locked->forceFill([
                'social_content_draft_id' => $draft->id,
                'approval_status' => 'pending',
                'locked_draft_id' => null,
                'locked_visual_asset_id' => null,
                'approved_by_user_id' => null,
                'approved_at' => null,
                'ready_to_publish_at' => null,
            ])->save();

            SocialContentApprovalEvent::query()->create([
                'tenant_id' => $tenant->id,
                'calendar_item_id' => $item->id,
                'user_id' => null,
                'action' => 'revision_completed',
                'from_status' => 'changes_requested',
                'to_status' => 'pending',
                'locked_draft_id' => null,
                'locked_visual_asset_id' => null,
                'comment' => sprintf(
                    'AI revision completed from Approval feedback (%s). Returned for human review.',
                    $route['scope'],
                ),
                'snapshot' => [
                    'approval_request_event_id' => $requestEvent->id,
                    'revision_scope' => $route['scope'],
                    'revised_draft_id' => $draft->id,
                    'revised_draft_version' => $draft->version,
                    'returned_to_approval_at' => now()->toIso8601String(),
                    'publishing_allowed' => false,
                ],
            ]);

            $this->updateRevision($requestEvent, [
                'status' => 'completed',
                'scope' => $route['scope'],
                'revised_draft_id' => $draft->id,
                'revised_draft_version' => $draft->version,
                'message' => 'Revision completed and returned to Approval.',
                'completed_at' => now()->toIso8601String(),
            ]);
        });
    }

    private function fail(
        Tenant $tenant,
        SocialContentCalendarItem $item,
        SocialContentApprovalEvent $event,
        string $message,
        ?SocialAutopilotRun $run = null,
        ?SocialAutopilotStep $step = null,
    ): void {
        $this->updateRevision($event, [
            'status' => 'failed',
            'message' => mb_substr($message, 0, 2000),
            'error' => mb_substr($message, 0, 4000),
            'completed_at' => now()->toIso8601String(),
        ]);

        if ($run) {
            $this->record(
                $tenant,
                $run,
                $step,
                'approval',
                'failed',
                'Approval revision failed',
                $message,
                [],
                ['calendar_item_id' => $item->id],
            );
        }
    }

    /** @param array<string,mixed> $changes */
    private function updateRevision(
        SocialContentApprovalEvent $event,
        array $changes,
    ): void {
        $event->refresh();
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
    }

    /** @return array{0:?SocialAutopilotRun,1:?SocialAutopilotStep} */
    private function commandContext(
        Tenant $tenant,
        SocialContentCalendarItem $item,
    ): array {
        $runs = SocialAutopilotRun::query()
            ->where('tenant_id', $tenant->id)
            ->with('steps')
            ->latest('id')
            ->limit(20)
            ->get();

        $run = $runs->first(function (SocialAutopilotRun $candidate) use ($item): bool {
            $calendar = $candidate->steps->firstWhere('stage', 'calendar');
            $result = is_array($calendar?->result)
                ? $calendar->result
                : [];

            return (int) ($result['calendar_plan_id'] ?? 0)
                === (int) $item->calendar_plan_id;
        }) ?? $runs->first();

        if (! $run) {
            return [null, null];
        }

        return [
            $run,
            $run->steps->firstWhere('stage', 'approval'),
        ];
    }

    /**
     * @param array<string,mixed> $metadata
     * @param array<string,mixed> $output
     */
    private function record(
        Tenant $tenant,
        ?SocialAutopilotRun $run,
        ?SocialAutopilotStep $step,
        string $agent,
        string $type,
        string $title,
        string $message,
        array $metadata = [],
        array $output = [],
    ): void {
        if (! $run) {
            return;
        }

        $this->activity->record(
            $tenant,
            $run,
            $step,
            $agent,
            $type,
            $title,
            $message,
            [],
            $output,
            $metadata,
        );
    }
}
