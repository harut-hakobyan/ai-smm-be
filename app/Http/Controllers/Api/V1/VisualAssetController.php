<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Jobs\RunVisualAssetPipelineJob;
use App\Models\SocialContentCalendarItem;
use App\Models\SocialContentCalendarPlan;
use App\Models\SocialPublication;
use App\Models\SocialVisualAsset;
use App\Models\SocialVisualGenerationRun;
use App\Models\Tenant;
use App\Services\Social\ResolveTenantSmmCapabilities;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class VisualAssetController extends Controller
{
    public function index(
        Tenant $tenant,
        ResolveTenantSmmCapabilities $capabilities,
    ): JsonResponse {
        $resolved = $capabilities->resolve($tenant);
        $latestRun = SocialVisualGenerationRun::query()
            ->where('tenant_id', $tenant->id)
            ->latest('id')
            ->first();

        $assets = SocialVisualAsset::query()
            ->where('tenant_id', $tenant->id)
            ->whereNull('archived_at')
            ->with(['review', 'draft:id,headline,content_type,language'])
            ->latest('id')
            ->limit(80)
            ->get()
            ->groupBy('asset_group_uuid')
            ->map(function ($versions, string $groupUuid) use ($tenant): array {
                $ordered = $versions->sortBy('version')->values();
                $latest = $ordered->last();

                return [
                    'asset_group_uuid' => $groupUuid,
                    'latest' => $latest ? $this->assetRow($tenant, $latest) : null,
                    'versions' => $ordered
                        ->map(fn (SocialVisualAsset $asset): array => $this->assetRow($tenant, $asset))
                        ->all(),
                ];
            })
            ->values();

        return response()->json([
            'data' => [
                'mode' => $resolved['mode'],
                'shadow_mode' => in_array($resolved['mode'], ['manual', 'draft'], true),
                'publishing_allowed' => $resolved['approved_publishing_allowed'],
                'enabled' => ($resolved['stages']['visual_creator'] ?? false) === true
                    && ($resolved['stages']['visual_critic'] ?? false) === true,
                'image_model' => (string) config(
                    'social.openai.visual.image_model',
                    'gpt-image-2.5-sunburst',
                ),
                'quality' => (string) config('social.openai.visual.quality', 'medium'),
                'latest_generation_run' => $latestRun,
                'groups' => $assets,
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

        abort_unless(
            filled(config('social.openai.api_key')),
            422,
            'OpenAI API key is not configured.',
        );
        abort_unless(
            ($resolved['stages']['visual_creator'] ?? false) === true,
            422,
            'Visual Creator is disabled for this tenant.',
        );
        abort_unless(
            ($resolved['stages']['visual_critic'] ?? false) === true,
            422,
            'Visual Critic is disabled for this tenant.',
        );

        $plan = SocialContentCalendarPlan::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'active')
            ->with('items.draft')
            ->latest('id')
            ->first();

        abort_unless($plan !== null, 422, 'Plan the content calendar before generating visuals.');
        abort_unless(
            $plan->items->contains(
                fn ($item): bool =>
                    $item->calendar_archived_at === null
                    && $item->approval_archived_at === null
                    && $item->draft?->status === 'approved'
            ),
            422,
            'The active calendar has no Critic-approved drafts.',
        );

        $active = SocialVisualGenerationRun::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('status', ['queued', 'running'])
            ->latest('id')
            ->first();

        if ($active) {
            return response()->json(['data' => $active], 202);
        }

        $run = SocialVisualGenerationRun::query()->create([
            'tenant_id' => $tenant->id,
            'calendar_plan_id' => $plan->id,
            'status' => 'queued',
            'request' => [
                'trigger' => 'dashboard',
                'triggered_by_user_id' => $request->user()?->id,
                'image_model' => (string) config(
                    'social.openai.visual.image_model',
                    'gpt-image-2.5-sunburst',
                ),
                'quality' => (string) config('social.openai.visual.quality', 'medium'),
                'critic_model' => (string) config(
                    'social.openai.visual.critic_model',
                    'gpt-5.6',
                ),
                'mode' => $resolved['mode'],
                'shadow_mode' => in_array($resolved['mode'], ['manual', 'draft'], true),
                'publishing_allowed' => $resolved['approved_publishing_allowed'],
            ],
        ]);

        RunVisualAssetPipelineJob::dispatch((int) $tenant->id, (int) $run->id);

        return response()->json(['data' => $run], 202);
    }

    public function destroy(
        Request $request,
        Tenant $tenant,
        string $assetGroupUuid,
    ): JsonResponse {
        $this->ensureCanManage($request, $tenant);

        $assets = SocialVisualAsset::query()
            ->where('tenant_id', $tenant->id)
            ->where('asset_group_uuid', $assetGroupUuid)
            ->get();

        abort_if($assets->isEmpty(), 404, 'Visual asset group was not found.');

        $setUuid = $assets
            ->map(fn (SocialVisualAsset $asset): mixed =>
                is_array($asset->metadata)
                    ? ($asset->metadata['carousel_set_uuid'] ?? null)
                    : null
            )
            ->filter(fn ($value): bool => is_string($value) && $value !== '')
            ->first();

        $query = SocialVisualAsset::query()
            ->where('tenant_id', $tenant->id);

        if (is_string($setUuid) && $setUuid !== '') {
            $query->where('metadata->carousel_set_uuid', $setUuid);
        } else {
            $query->where('asset_group_uuid', $assetGroupUuid);
        }

        $assetIds = (clone $query)->pluck('id')->map('intval')->values()->all();

        $query->update([
            'archived_at' => now(),
            'updated_at' => now(),
        ]);

        $this->invalidateUnpublishedLocks($tenant, $assetIds);

        return response()->json([
            'data' => [
                'asset_group_uuid' => $assetGroupUuid,
                'archived_assets' => count($assetIds),
                'mode' => 'archived',
            ],
        ]);
    }

    public function destroyAll(
        Request $request,
        Tenant $tenant,
    ): JsonResponse {
        $this->ensureCanManage($request, $tenant);

        $assetIds = SocialVisualAsset::query()
            ->where('tenant_id', $tenant->id)
            ->whereNull('archived_at')
            ->pluck('id')
            ->map('intval')
            ->values()
            ->all();

        if ($assetIds === []) {
            return response()->json([
                'data' => ['archived_assets' => 0],
            ]);
        }

        SocialVisualAsset::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('id', $assetIds)
            ->update([
                'archived_at' => now(),
                'updated_at' => now(),
            ]);

        $this->invalidateUnpublishedLocks($tenant, $assetIds);

        return response()->json([
            'data' => ['archived_assets' => count($assetIds)],
        ]);
    }

    /** @param list<int> $assetIds */
    private function invalidateUnpublishedLocks(
        Tenant $tenant,
        array $assetIds,
    ): void {
        if ($assetIds === []) {
            return;
        }

        $items = SocialContentCalendarItem::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('locked_visual_asset_id', $assetIds)
            ->where('status', '!=', 'published')
            ->get();

        foreach ($items as $item) {
            SocialPublication::query()
                ->where('tenant_id', $tenant->id)
                ->where('calendar_item_id', $item->id)
                ->where('status', '!=', 'published')
                ->update([
                    'archived_at' => now(),
                    'updated_at' => now(),
                ]);

            $item->forceFill([
                'approval_status' => 'pending',
                'locked_draft_id' => null,
                'locked_visual_asset_id' => null,
                'approved_by_user_id' => null,
                'approved_at' => null,
                'ready_to_publish_at' => null,
            ])->save();
        }
    }

    public function file(Tenant $tenant, int $asset): StreamedResponse
    {
        $visual = SocialVisualAsset::query()
            ->where('tenant_id', $tenant->id)
            ->whereKey($asset)
            ->firstOrFail();

        $disk = Storage::disk($visual->disk);
        abort_unless($disk->exists($visual->path), 404);

        return $disk->response(
            $visual->path,
            null,
            [
                'Content-Type' => $visual->mime_type,
                'Cache-Control' => 'private, max-age=3600',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }

    /** @return array<string,mixed> */
    private function assetRow(Tenant $tenant, SocialVisualAsset $asset): array
    {
        $metadata = is_array($asset->metadata) ? $asset->metadata : [];
        $sourceMediaAssetId = is_numeric($metadata['source_media_asset_id'] ?? null)
            ? (int) $metadata['source_media_asset_id']
            : null;
        $realSourceMedia = ($metadata['real_source_media'] ?? false) === true
            || $sourceMediaAssetId !== null;

        return [
            'id' => $asset->id,
            'tenant_id' => $asset->tenant_id,
            'visual_generation_run_id' => $asset->visual_generation_run_id,
            'calendar_item_id' => $asset->calendar_item_id,
            'social_content_draft_id' => $asset->social_content_draft_id,
            'asset_group_uuid' => $asset->asset_group_uuid,
            'supersedes_asset_id' => $asset->supersedes_asset_id,
            'version' => $asset->version,
            'status' => $asset->status,
            'asset_type' => $asset->asset_type,
            'purpose' => $asset->purpose,
            'mime_type' => $asset->mime_type,
            'width' => $asset->width,
            'height' => $asset->height,
            'bytes' => $asset->bytes,
            'model' => $asset->model,
            'origin' => $realSourceMedia ? 'source_media' : 'generated',
            'source_media_asset_id' => $sourceMediaAssetId,
            'source_selection_confidence' => is_string($metadata['selection_confidence'] ?? null)
                ? $metadata['selection_confidence']
                : null,
            'source_selection_rationale' => is_string($metadata['selection_rationale'] ?? null)
                ? $metadata['selection_rationale']
                : (is_array($metadata['reel_blueprint'] ?? null)
                    && is_string($metadata['reel_blueprint']['rationale'] ?? null)
                        ? $metadata['reel_blueprint']['rationale']
                        : null),
            'generated_at' => $asset->generated_at?->toIso8601String(),
            'approved_at' => $asset->approved_at?->toIso8601String(),
            'file_url' => '/api/v1/tenants/'.
                rawurlencode($tenant->getRouteKey()).
                '/visual-assets/'.$asset->id.'/file',
            'draft' => $asset->draft ? [
                'id' => $asset->draft->id,
                'headline' => $asset->draft->headline,
                'content_type' => $asset->draft->content_type,
                'language' => $asset->draft->language,
            ] : null,
            'review' => $asset->review ? [
                'id' => $asset->review->id,
                'status' => $asset->review->status,
                'score' => $asset->review->score,
                'brief_alignment_score' => $asset->review->brief_alignment_score,
                'factual_visual_safety_score' => $asset->review->factual_visual_safety_score,
                'brand_fit_score' => $asset->review->brand_fit_score,
                'platform_fit_score' => $asset->review->platform_fit_score,
                'text_safety_score' => $asset->review->text_safety_score,
                'rationale' => $asset->review->rationale,
                'issues' => $asset->review->issues ?? [],
                'suggestions' => $asset->review->suggestions ?? [],
            ] : null,
            'created_at' => $asset->created_at?->toIso8601String(),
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
