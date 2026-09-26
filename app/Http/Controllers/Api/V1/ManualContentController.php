<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Jobs\RunManualContentCreationJob;
use App\Models\SmmDirectorRun;
use App\Models\SocialContentGenerationRun;
use App\Models\Tenant;
use App\Services\Social\GenerateVisualImage;
use App\Services\Social\ResolveTenantSmmCapabilities;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class ManualContentController extends Controller
{
    public function index(Request $request, Tenant $tenant): JsonResponse
    {
        $this->ensureCanManage($request, $tenant);

        $runs = SocialContentGenerationRun::query()
            ->where('tenant_id', $tenant->id)
            ->where('request->trigger', 'manual_create')
            ->whereNull('manual_archived_at')
            ->with(['drafts' => fn ($query) => $query->latest('id')])
            ->latest('id')
            ->limit(10)
            ->get();

        return response()->json([
            'data' => $runs->map(fn (SocialContentGenerationRun $run): array =>
                $this->row($run)
            )->all(),
        ]);
    }

    public function show(
        Request $request,
        Tenant $tenant,
        SocialContentGenerationRun $generationRun,
    ): JsonResponse {
        $this->ensureCanManage($request, $tenant);

        abort_unless(
            $generationRun->tenant_id === $tenant->id
            && $generationRun->manual_archived_at === null
            && ($generationRun->request['trigger'] ?? null) === 'manual_create',
            404,
        );

        $generationRun->load('drafts');

        return response()->json([
            'data' => $this->row($generationRun),
        ]);
    }

    public function destroy(
        Request $request,
        Tenant $tenant,
        SocialContentGenerationRun $generationRun,
    ): JsonResponse {
        $this->ensureCanManage($request, $tenant);

        abort_unless(
            $generationRun->tenant_id === $tenant->id
            && ($generationRun->request['trigger'] ?? null) === 'manual_create'
            && $generationRun->manual_archived_at === null,
            404,
        );

        abort_if(
            in_array($generationRun->status, ['queued', 'running'], true),
            422,
            'An active manual generation run cannot be removed.',
        );

        $generationRun->forceFill([
            'manual_archived_at' => now(),
        ])->save();

        return response()->json([
            'data' => [
                'generation_run_id' => $generationRun->id,
                'mode' => 'archived',
            ],
        ]);
    }

    public function destroyAll(
        Request $request,
        Tenant $tenant,
    ): JsonResponse {
        $this->ensureCanManage($request, $tenant);

        $count = SocialContentGenerationRun::query()
            ->where('tenant_id', $tenant->id)
            ->where('request->trigger', 'manual_create')
            ->whereNull('manual_archived_at')
            ->whereNotIn('status', ['queued', 'running'])
            ->update([
                'manual_archived_at' => now(),
                'updated_at' => now(),
            ]);

        return response()->json([
            'data' => ['archived_runs' => $count],
        ]);
    }

    public function store(
        Request $request,
        Tenant $tenant,
        ResolveTenantSmmCapabilities $capabilities,
    ): JsonResponse {
        $this->ensureCanManage($request, $tenant);

        $validated = $request->validate([
            'content_type' => [
                'required',
                Rule::in(['photo', 'carousel', 'reel', 'story', 'story_video']),
            ],
            'topic' => ['required', 'string', 'max:1000'],
            'goal' => ['nullable', 'string', 'max:1000'],
            'language' => ['required', 'string', 'max:16'],
            'target_audience' => ['nullable', 'string', 'max:500'],
            'funnel_stage' => [
                'nullable',
                Rule::in(['discovery', 'consideration', 'intent', 'trust', 'retention']),
            ],
            'cta' => ['nullable', 'string', 'max:400'],
            'story_overlay_mode' => [
                'sometimes',
                Rule::in(['auto', 'poll', 'cta', 'minimal', 'none']),
            ],
            'story_rendering_mode' => [
                'sometimes',
                Rule::in(['system', 'ai_full_creative']),
            ],
            'image_generation_provider' => [
                'sometimes',
                Rule::in([
                    GenerateVisualImage::PROVIDER_OPENAI,
                    GenerateVisualImage::PROVIDER_GEMINI,
                ]),
            ],
            'image_generation_model' => [
                'sometimes',
                'string',
                'max:100',
            ],
            'generation_mode' => [
                'sometimes',
                Rule::in(['quick', 'autopilot_like']),
            ],
            'use_latest_director_context' => ['sometimes', 'boolean'],
            'post_generation_action' => [
                'sometimes',
                Rule::in(['draft', 'approval', 'schedule']),
            ],
            'scheduled_for' => [
                'nullable',
                'required_if:post_generation_action,schedule',
                'date',
            ],
        ]);

        $resolved = $capabilities->resolve($tenant);

        foreach (['creator', 'critic', 'visual_creator', 'visual_critic'] as $stage) {
            abort_unless(
                ($resolved['stages'][$stage] ?? false) === true,
                422,
                ucfirst(str_replace('_', ' ', $stage)).' is disabled for this tenant.',
            );
        }

        $generatable = is_array(
            $resolved['content_generation']['generatable_content_types'] ?? null,
        )
            ? $resolved['content_generation']['generatable_content_types']
            : [];

        abort_unless(
            in_array($validated['content_type'], $generatable, true),
            422,
            'The selected content format is not currently generatable for this tenant.',
        );

        $directorRun = SmmDirectorRun::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'completed')
            ->whereNotNull('result')
            ->latest('id')
            ->first();

        abort_unless(
            $directorRun !== null,
            422,
            'Run the SMM Director successfully at least once before using Manual Create.',
        );

        $active = SocialContentGenerationRun::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('status', ['queued', 'running'])
            ->latest('id')
            ->first();

        abort_if(
            $active !== null,
            409,
            'Another Creator run is already active for this tenant.',
        );

        $generationMode = (string) ($validated['generation_mode'] ?? 'autopilot_like');
        $useDirectorContext = (bool) (
            $validated['use_latest_director_context']
            ?? ($generationMode === 'autopilot_like')
        );
        $action = (string) ($validated['post_generation_action'] ?? 'draft');
        $goal = trim((string) ($validated['goal'] ?? ''));
        $topic = trim((string) $validated['topic']);
        $imageProvider = (string) (
            $validated['image_generation_provider']
            ?? config('social.image_generation.default_provider', 'openai')
        );
        $imageModel = (string) (
            $validated['image_generation_model']
            ?? ($imageProvider === GenerateVisualImage::PROVIDER_GEMINI
                ? config(
                    'social.image_generation.gemini.default_model',
                    'gemini-3.1-flash-image',
                )
                : config(
                    'social.openai.visual.image_model',
                    'gpt-image-2.5-sunburst',
                ))
        );

        abort_unless(
            GenerateVisualImage::supports(
                $imageProvider,
                $imageModel,
            ),
            422,
            'Unsupported image generation provider/model combination.',
        );

        $run = SocialContentGenerationRun::query()->create([
            'tenant_id' => $tenant->id,
            'smm_director_run_id' => $directorRun->id,
            'status' => 'queued',
            'request' => [
                'trigger' => 'manual_create',
                'triggered_by_user_id' => $request->user()?->id,
                'requested_draft_count' => 1,
                'generation_mode' => $generationMode,
                'use_latest_director_context' => $useDirectorContext,
                'post_generation_action' => $action,
                'scheduled_for' => $validated['scheduled_for'] ?? null,
                'story_overlay_mode' => $validated['content_type'] === 'story'
                    ? (string) ($validated['story_overlay_mode'] ?? 'auto')
                    : 'none',
                'story_rendering_mode' => $validated['content_type'] === 'story'
                    ? (string) ($validated['story_rendering_mode'] ?? 'system')
                    : 'system',
                'image_generation_provider' => $imageProvider,
                'image_generation_model' => $imageModel,
                'manual_direction' => [
                    'source' => 'manual',
                    'content_type' => $validated['content_type'],
                    'language' => trim((string) $validated['language']),
                    'funnel_stage' => $validated['funnel_stage'] ?? 'consideration',
                    'target_audience' => isset($validated['target_audience'])
                        ? trim((string) $validated['target_audience'])
                        : null,
                    'content_pillar' => $goal !== ''
                        ? mb_substr($goal, 0, 191)
                        : 'manual_content',
                    'angle' => $topic,
                    'hook_direction' => $goal !== '' ? $goal : $topic,
                    'content_role' => 'manual_request',
                    'topic' => $topic,
                    'goal' => $goal !== '' ? $goal : null,
                    'requested_cta' => isset($validated['cta'])
                        ? trim((string) $validated['cta'])
                        : null,
                    'rationale' => 'Owner/admin manually requested this content while preserving the standard Creator/Critic quality pipeline.',
                    'evidence' => ['manual_owner_request'],
                ],
            ],
        ]);

        RunManualContentCreationJob::dispatch(
            (int) $tenant->id,
            (int) $run->id,
        );

        return response()->json([
            'data' => $this->row($run),
        ], 202);
    }

    /** @return array<string,mixed> */
    private function row(SocialContentGenerationRun $run): array
    {
        $request = is_array($run->request) ? $run->request : [];
        $result = is_array($run->result) ? $run->result : [];
        $draft = $run->relationLoaded('drafts')
            ? $run->drafts->sortByDesc('id')->first()
            : null;

        return [
            'id' => $run->id,
            'status' => $run->status,
            'content_type' => $request['manual_direction']['content_type'] ?? null,
            'topic' => $request['manual_direction']['topic'] ?? null,
            'goal' => $request['manual_direction']['goal'] ?? null,
            'language' => $request['manual_direction']['language'] ?? null,
            'generation_mode' => $request['generation_mode'] ?? 'autopilot_like',
            'use_latest_director_context' =>
                (bool) ($request['use_latest_director_context'] ?? true),
            'post_generation_action' => $request['post_generation_action'] ?? 'draft',
            'story_overlay_mode' => $request['story_overlay_mode'] ?? 'auto',
            'story_rendering_mode' => $request['story_rendering_mode'] ?? 'system',
            'image_generation_provider' =>
                $request['image_generation_provider'] ?? 'openai',
            'image_generation_model' =>
                $request['image_generation_model']
                    ?? config(
                        'social.openai.visual.image_model',
                        'gpt-image-2.5-sunburst',
                    ),
            'scheduled_for' => $request['scheduled_for'] ?? null,
            'manual_content' => is_array($result['manual_content'] ?? null)
                ? $result['manual_content']
                : null,
            'draft' => $draft ? [
                'id' => $draft->id,
                'status' => $draft->status,
                'headline' => $draft->headline,
                'content_type' => $draft->content_type,
                'language' => $draft->language,
            ] : null,
            'error' => $run->error,
            'started_at' => $run->started_at?->toIso8601String(),
            'completed_at' => $run->completed_at?->toIso8601String(),
            'created_at' => $run->created_at?->toIso8601String(),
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
