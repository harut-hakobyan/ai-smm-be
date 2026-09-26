<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Jobs\RunCreatorCriticPipelineJob;
use App\Models\SmmDirectorRun;
use App\Models\SocialContentApprovalEvent;
use App\Models\SocialContentCalendarItem;
use App\Models\SocialContentDraft;
use App\Models\SocialContentGenerationRun;
use App\Models\SocialPublication;
use App\Models\SocialVisualAsset;
use App\Models\Tenant;
use App\Services\Social\ResolveTenantSmmCapabilities;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ContentDraftController extends Controller
{
    public function index(
        Tenant $tenant,
        ResolveTenantSmmCapabilities $capabilities,
    ): JsonResponse {
        $resolved = $capabilities->resolve($tenant);
        $latestRun = SocialContentGenerationRun::query()
            ->where('tenant_id', $tenant->id)
            ->latest('id')
            ->first();

        $drafts = SocialContentDraft::query()
            ->where('tenant_id', $tenant->id)
            ->whereNull('archived_at')
            ->with('review')
            ->latest('id')
            ->limit(60)
            ->get()
            ->groupBy('draft_group_uuid')
            ->map(function ($versions, string $groupUuid): array {
                $ordered = $versions->sortBy('version')->values();
                $latest = $ordered->last();

                return [
                    'draft_group_uuid' => $groupUuid,
                    'latest' => $latest ? $this->draftRow($latest) : null,
                    'versions' => $ordered
                        ->map(fn (SocialContentDraft $draft): array => $this->draftRow($draft))
                        ->all(),
                ];
            })
            ->values();

        return response()->json([
            'data' => [
                'mode' => $resolved['mode'],
                'shadow_mode' => in_array($resolved['mode'], ['manual', 'draft'], true),
                'publishing_allowed' => $resolved['approved_publishing_allowed'],
                'creator_enabled' => ($resolved['stages']['creator'] ?? false) === true,
                'critic_enabled' => ($resolved['stages']['critic'] ?? false) === true,
                'latest_generation_run' => $latestRun,
                'groups' => $drafts,
            ],
        ]);
    }

    public function generate(
        Request $request,
        Tenant $tenant,
        ResolveTenantSmmCapabilities $capabilities,
    ): JsonResponse {
        $resolved = $capabilities->resolve($tenant);
        $this->ensureCanManage($request, $tenant);

        $validated = $request->validate([
            'draft_count' => ['sometimes', 'integer', 'min:1', 'max:7'],
        ]);

        abort_unless(
            filled(config('social.openai.api_key')),
            422,
            'OpenAI API key is not configured.',
        );
        abort_unless(
            ($resolved['stages']['creator'] ?? false) === true,
            422,
            'Creator is disabled for this tenant.',
        );
        abort_unless(
            ($resolved['stages']['critic'] ?? false) === true,
            422,
            'Critic is disabled for this tenant.',
        );

        $active = SocialContentGenerationRun::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('status', ['queued', 'running'])
            ->latest('id')
            ->first();

        if ($active) {
            return response()->json(['data' => $active], 202);
        }

        $directorRun = SmmDirectorRun::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'completed')
            ->whereNotNull('result')
            ->latest('id')
            ->first();

        abort_unless(
            $directorRun !== null,
            422,
            'Run the SMM Director successfully before generating drafts.',
        );

        $recommendations = is_array($directorRun->result['recommendations'] ?? null)
            ? $directorRun->result['recommendations']
            : [];

        abort_unless(
            count($recommendations) >= 3,
            422,
            'The latest Director result does not contain three strategy directions.',
        );

        $run = SocialContentGenerationRun::query()->create([
            'tenant_id' => $tenant->id,
            'smm_director_run_id' => $directorRun->id,
            'status' => 'queued',
            'request' => [
                'trigger' => 'dashboard',
                'triggered_by_user_id' => $request->user()?->id,
                'creator_model' => (string) config('social.openai.creator.model', 'gpt-5.6'),
                'critic_model' => (string) config('social.openai.critic.model', 'gpt-5.6'),
                'mode' => $resolved['mode'],
                'shadow_mode' => in_array($resolved['mode'], ['manual', 'draft'], true),
                'publishing_allowed' => $resolved['approved_publishing_allowed'],
                'requested_draft_count' => isset($validated['draft_count'])
                    ? (int) $validated['draft_count']
                    : null,
            ],
        ]);

        RunCreatorCriticPipelineJob::dispatch((int) $tenant->id, (int) $run->id);

        return response()->json(['data' => $run], 202);
    }

    public function destroy(
        Request $request,
        Tenant $tenant,
        string $draftGroupUuid,
    ): JsonResponse {
        $this->ensureCanManage($request, $tenant);

        $drafts = SocialContentDraft::query()
            ->where('tenant_id', $tenant->id)
            ->where('draft_group_uuid', $draftGroupUuid)
            ->get();

        abort_if($drafts->isEmpty(), 404, 'Draft group was not found.');

        $result = DB::transaction(
            fn (): array => $this->removeGroup($tenant, $draftGroupUuid),
        );

        return response()->json(['data' => $result]);
    }

    public function destroyAll(
        Request $request,
        Tenant $tenant,
    ): JsonResponse {
        $this->ensureCanManage($request, $tenant);

        $groupUuids = SocialContentDraft::query()
            ->where('tenant_id', $tenant->id)
            ->whereNull('archived_at')
            ->distinct()
            ->pluck('draft_group_uuid')
            ->filter()
            ->values();

        $summary = DB::transaction(function () use ($tenant, $groupUuids): array {
            $deleted = 0;
            $archived = 0;
            $removed = 0;

            foreach ($groupUuids as $groupUuid) {
                $result = $this->removeGroup($tenant, (string) $groupUuid);
                $removed++;

                if ($result['mode'] === 'deleted') {
                    $deleted++;
                } else {
                    $archived++;
                }
            }

            return [
                'removed_groups' => $removed,
                'deleted_groups' => $deleted,
                'archived_groups' => $archived,
            ];
        });

        return response()->json(['data' => $summary]);
    }

    /**
     * @return array{
     *   draft_group_uuid:string,
     *   mode:string,
     *   removed_versions:int
     * }
     */
    private function removeGroup(
        Tenant $tenant,
        string $draftGroupUuid,
    ): array {
        $drafts = SocialContentDraft::query()
            ->where('tenant_id', $tenant->id)
            ->where('draft_group_uuid', $draftGroupUuid)
            ->get();

        if ($drafts->isEmpty()) {
            return [
                'draft_group_uuid' => $draftGroupUuid,
                'mode' => 'deleted',
                'removed_versions' => 0,
            ];
        }

        $ids = $drafts->pluck('id')->map('intval')->values()->all();
        $referenced = $this->groupIsReferenced($tenant, $ids);

        if ($referenced) {
            SocialContentDraft::query()
                ->where('tenant_id', $tenant->id)
                ->where('draft_group_uuid', $draftGroupUuid)
                ->update([
                    'archived_at' => now(),
                    'updated_at' => now(),
                ]);

            return [
                'draft_group_uuid' => $draftGroupUuid,
                'mode' => 'archived',
                'removed_versions' => count($ids),
            ];
        }

        SocialContentDraft::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('id', $ids)
            ->delete();

        return [
            'draft_group_uuid' => $draftGroupUuid,
            'mode' => 'deleted',
            'removed_versions' => count($ids),
        ];
    }

    /**
     * @param list<int> $draftIds
     */
    private function groupIsReferenced(
        Tenant $tenant,
        array $draftIds,
    ): bool {
        if ($draftIds === []) {
            return false;
        }

        $calendarReferenced = SocialContentCalendarItem::query()
            ->where('tenant_id', $tenant->id)
            ->where(function ($query) use ($draftIds): void {
                $query
                    ->whereIn('social_content_draft_id', $draftIds)
                    ->orWhereIn('locked_draft_id', $draftIds);
            })
            ->exists();

        if ($calendarReferenced) {
            return true;
        }

        if (SocialVisualAsset::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('social_content_draft_id', $draftIds)
            ->exists()) {
            return true;
        }

        if (SocialContentApprovalEvent::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('locked_draft_id', $draftIds)
            ->exists()) {
            return true;
        }

        return SocialPublication::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('locked_draft_id', $draftIds)
            ->exists();
    }

    /** @return array<string,mixed> */
    private function draftRow(SocialContentDraft $draft): array
    {
        return [
            'id' => $draft->id,
            'tenant_id' => $draft->tenant_id,
            'smm_director_run_id' => $draft->smm_director_run_id,
            'generation_run_id' => $draft->generation_run_id,
            'draft_group_uuid' => $draft->draft_group_uuid,
            'supersedes_draft_id' => $draft->supersedes_draft_id,
            'version' => $draft->version,
            'status' => $draft->status,
            'language' => $draft->language,
            'content_type' => $draft->content_type,
            'funnel_stage' => $draft->funnel_stage,
            'target_audience' => $draft->target_audience,
            'content_pillar' => $draft->content_pillar,
            'angle' => $draft->angle,
            'hook' => $draft->hook,
            'headline' => $draft->headline,
            'caption' => $draft->caption,
            'cta' => $draft->cta,
            'hashtags' => $draft->hashtags ?? [],
            'visual_brief' => $draft->visual_brief,
            'approved_at' => $draft->approved_at?->toIso8601String(),
            'review' => $draft->review ? [
                'id' => $draft->review->id,
                'status' => $draft->review->status,
                'score' => $draft->review->score,
                'factual_safety_score' => $draft->review->factual_safety_score,
                'brand_fit_score' => $draft->review->brand_fit_score,
                'language_quality_score' => $draft->review->language_quality_score,
                'repetition_safety_score' => $draft->review->repetition_safety_score,
                'rationale' => $draft->review->rationale,
                'issues' => $draft->review->issues ?? [],
                'suggestions' => $draft->review->suggestions ?? [],
            ] : null,
            'created_at' => $draft->created_at?->toIso8601String(),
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
