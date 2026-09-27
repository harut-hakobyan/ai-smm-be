<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SmmDirectorRun;
use App\Models\SocialContentDraft;
use App\Models\SocialContentGenerationRun;
use App\Models\Tenant;
use Throwable;

final class RunCreatorCriticPipeline
{
    public function __construct(
        private readonly GenerateTenantContentDrafts $creator,
        private readonly ReviewTenantContentDraft $critic,
        private readonly ReviseTenantContentDraft $reviser,
        private readonly ResolveTenantSmmCapabilities $capabilities,
    ) {
    }

    public function run(
        Tenant $tenant,
        SmmDirectorRun $directorRun,
        SocialContentGenerationRun $generationRun,
    ): SocialContentGenerationRun {
        $generationRun->forceFill([
            'status' => 'running',
            'started_at' => now(),
            'error' => null,
        ])->save();

        try {
            $initialDrafts = $this->creator->generate($tenant, $directorRun, $generationRun);
            $latestDrafts = collect();

            $settings = $tenant->settings()->first();
            $criticAutoMode = $settings?->critic_auto_mode !== false;
            $maxCriticRevisions = $criticAutoMode
                ? 1
                : max(
                    0,
                    min(
                        3,
                        (int) ($settings?->critic_max_revisions ?? 1),
                    ),
                );

            foreach ($initialDrafts as $draft) {
                $review = $this->critic->review($tenant, $draft);
                $latest = $draft->refresh();
                $revisionAttempt = 0;

                while ($review->status === 'needs_revision'
                    && $revisionAttempt < $maxCriticRevisions) {
                    $revisionAttempt++;
                    $latest = $this->reviser->revise(
                        $tenant,
                        $latest,
                        $review,
                    );
                    $review = $this->critic->review($tenant, $latest);
                    $latest = $latest->refresh();
                }

                $latestDrafts->push($latest);
            }

            $resolved = $this->capabilities->resolve($tenant);

            $summary = [
                'groups' => $latestDrafts->count(),
                'approved' => $latestDrafts->where('status', 'approved')->count(),
                'needs_revision' => $latestDrafts->where('status', 'needs_revision')->count(),
                'rejected' => $latestDrafts->where('status', 'rejected')->count(),
                'latest_draft_ids' => $latestDrafts->pluck('id')->map('intval')->values()->all(),
                'mode' => $resolved['mode'],
                'shadow_mode' => in_array($resolved['mode'], ['manual', 'draft'], true),
                'publishing_allowed' => $resolved['approved_publishing_allowed'],
                'critic_policy' => [
                    'mode' => $criticAutoMode ? 'auto' : 'custom',
                    'approval_threshold' => $criticAutoMode
                        ? null
                        : max(
                            0,
                            min(
                                100,
                                (int) (
                                    $settings?->critic_approval_threshold
                                    ?? 85
                                ),
                            ),
                        ),
                    'max_revisions' => $maxCriticRevisions,
                ],
            ];

            $generationRun->forceFill([
                'status' => 'completed',
                'result' => $summary,
                'completed_at' => now(),
            ])->save();

            return $generationRun->refresh();
        } catch (Throwable $exception) {
            $generationRun->forceFill([
                'status' => 'failed',
                'error' => mb_substr($exception->getMessage(), 0, 4000),
                'completed_at' => now(),
            ])->save();

            throw $exception;
        }
    }
}