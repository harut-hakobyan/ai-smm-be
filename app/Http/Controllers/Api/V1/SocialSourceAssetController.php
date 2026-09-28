<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Jobs\AnalyzeTenantSourceImageJob;
use App\Jobs\AnalyzeTenantSourceVideoJob;
use App\Models\SocialAssetRequest;
use App\Models\SocialSourceAsset;
use App\Models\Tenant;
use App\Services\Social\AnalyzeTenantSourceImage;
use App\Services\Social\AnalyzeTenantSourceVideo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Process\Process;

final class SocialSourceAssetController extends Controller
{
    public function index(Tenant $tenant): JsonResponse
    {
        $assets = SocialSourceAsset::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'active')
            ->latest('id')
            ->limit(200)
            ->get()
            ->map(fn (SocialSourceAsset $asset): array => $this->row($tenant, $asset))
            ->values();

        return response()->json(['data' => $assets]);
    }

    public function store(Request $request, Tenant $tenant): JsonResponse
    {
        $this->ensureCanManage($request, $tenant);

        $validated = $request->validate([
            'file' => [
                'required',
                'file',
                'max:153600',
                'mimetypes:image/jpeg,image/png,image/webp,video/mp4,video/quicktime',
            ],
            'title' => ['nullable', 'string', 'max:191'],
            'alt_text' => ['nullable', 'string', 'max:1000'],
            'tags' => ['nullable', 'array', 'max:20'],
            'tags.*' => ['string', 'max:60'],
            'asset_request_id' => ['nullable', 'integer'],
        ]);

        $assetRequest = isset($validated['asset_request_id'])
            ? SocialAssetRequest::query()
                ->where('tenant_id', $tenant->id)
                ->whereKey((int) $validated['asset_request_id'])
                ->where('status', 'waiting')
                ->first()
            : null;

        if (isset($validated['asset_request_id'])) {
            abort_unless(
                $assetRequest !== null,
                422,
                'This Director asset request is no longer waiting for media.',
            );
        }

        $file = $request->file('file');
        abort_unless($file !== null && $file->isValid(), 422, 'Invalid media upload.');

        $mime = (string) ($file->getMimeType() ?: $file->getClientMimeType());
        $assetType = str_starts_with($mime, 'video/') ? 'video' : 'image';

        abort_unless(
            $assetRequest === null || $assetRequest->asset_type === $assetType,
            422,
            'This Director request needs a '.$assetRequest?->asset_type.' asset.',
        );

        $uuid = (string) Str::uuid();
        $extension = match ($mime) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'video/mp4' => 'mp4',
            'video/quicktime' => 'mov',
            default => null,
        };

        abort_unless($extension !== null, 422, 'Unsupported media type.');

        $directory = 'tenants/'.$tenant->id.'/source-assets/'.$uuid;
        $fileName = 'source.'.$extension;
        $path = Storage::disk('local')->putFileAs($directory, $file, $fileName);

        abort_unless(is_string($path) && $path !== '', 500, 'Unable to store media asset.');

        try {
            $metadata = $assetType === 'video'
                ? $this->videoMetadata((string) $file->getRealPath())
                : $this->imageMetadata((string) $file->getRealPath());

            $asset = SocialSourceAsset::query()->create([
                'uuid' => $uuid,
                'tenant_id' => $tenant->id,
                'created_by_user_id' => $request->user()?->id,
                'status' => 'active',
                'ai_enabled' => true,
                'asset_type' => $assetType,
                'source_type' => 'upload',
                'disk' => 'local',
                'path' => $path,
                'original_name' => mb_substr((string) $file->getClientOriginalName(), 0, 255),
                'mime_type' => $mime,
                'bytes' => (int) ($file->getSize() ?: 0),
                'width' => $metadata['width'],
                'height' => $metadata['height'],
                'duration_ms' => $metadata['duration_ms'],
                'orientation' => $metadata['orientation'],
                'title' => isset($validated['title'])
                    ? mb_substr(trim((string) $validated['title']), 0, 191)
                    : null,
                'alt_text' => isset($validated['alt_text'])
                    ? mb_substr(trim((string) $validated['alt_text']), 0, 1000)
                    : null,
                'tags' => collect($validated['tags'] ?? [])
                    ->filter(static fn ($tag): bool => is_string($tag) && trim($tag) !== '')
                    ->map(static fn (string $tag): string => mb_substr(trim($tag), 0, 60))
                    ->unique()
                    ->take(20)
                    ->values()
                    ->all(),
                'metadata' => [
                    'uploaded_at' => now()->toIso8601String(),
                    'original_extension' => $file->getClientOriginalExtension(),
                    'asset_request_id' => $assetRequest?->id,
                ],
                'usage_count' => 0,
            ]);

            $this->queueAnalysis($asset);

            return response()->json([
                'data' => $this->row($tenant, $asset),
            ], 201);
        } catch (\Throwable $exception) {
            Storage::disk('local')->delete($path);

            throw $exception;
        }
    }

    public function update(
        Request $request,
        Tenant $tenant,
        SocialSourceAsset $sourceAsset,
    ): JsonResponse {
        $this->ensureCanManage($request, $tenant);
        abort_unless($sourceAsset->tenant_id === $tenant->id, 404);

        $validated = $request->validate([
            'ai_enabled' => ['sometimes', 'boolean'],
            'title' => ['sometimes', 'nullable', 'string', 'max:191'],
            'alt_text' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'tags' => ['sometimes', 'array', 'max:20'],
            'tags.*' => ['string', 'max:60'],
        ]);

        if (array_key_exists('title', $validated)) {
            $validated['title'] = filled($validated['title'] ?? null)
                ? mb_substr(trim((string) $validated['title']), 0, 191)
                : null;
        }

        if (array_key_exists('alt_text', $validated)) {
            $validated['alt_text'] = filled($validated['alt_text'] ?? null)
                ? mb_substr(trim((string) $validated['alt_text']), 0, 1000)
                : null;
        }

        if (array_key_exists('tags', $validated)) {
            $validated['tags'] = collect($validated['tags'])
                ->filter(static fn ($tag): bool => is_string($tag) && trim($tag) !== '')
                ->map(static fn (string $tag): string => mb_substr(trim($tag), 0, 60))
                ->unique()
                ->take(20)
                ->values()
                ->all();
        }

        $sourceAsset->forceFill($validated)->save();
        $sourceAsset->refresh();

        if ($sourceAsset->ai_enabled === true) {
            $metadata = is_array($sourceAsset->metadata) ? $sourceAsset->metadata : [];
            $profileKey = $sourceAsset->asset_type === 'video'
                ? 'video_profile'
                : 'image_profile';

            if (! is_array($metadata[$profileKey] ?? null)) {
                $this->queueAnalysis($sourceAsset);
            }
        }

        return response()->json([
            'data' => $this->row($tenant, $sourceAsset),
        ]);
    }

    public function file(
        Tenant $tenant,
        SocialSourceAsset $sourceAsset,
    ): StreamedResponse {
        abort_unless($sourceAsset->tenant_id === $tenant->id, 404);

        $disk = Storage::disk($sourceAsset->disk);
        abort_unless($disk->exists($sourceAsset->path), 404);

        return $disk->response(
            $sourceAsset->path,
            $sourceAsset->original_name,
            [
                'Content-Type' => $sourceAsset->mime_type,
                'Cache-Control' => 'private, max-age=3600',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }

    public function destroy(
        Request $request,
        Tenant $tenant,
        SocialSourceAsset $sourceAsset,
    ): JsonResponse {
        $this->ensureCanManage($request, $tenant);
        abort_unless($sourceAsset->tenant_id === $tenant->id, 404);

        $sourceAsset->forceFill(['status' => 'archived'])->save();

        return response()->json([
            'data' => $this->row($tenant, $sourceAsset->refresh()),
        ]);
    }

    private function queueAnalysis(SocialSourceAsset $asset): void
    {
        if ($asset->ai_enabled !== true) {
            return;
        }

        if ($asset->asset_type === 'video') {
            AnalyzeTenantSourceVideoJob::dispatch(
                (int) $asset->tenant_id,
                (int) $asset->id,
            );

            return;
        }

        AnalyzeTenantSourceImageJob::dispatch(
            (int) $asset->tenant_id,
            (int) $asset->id,
        );
    }

    /** @return array{width:?int,height:?int,duration_ms:?int,orientation:?string} */
    private function imageMetadata(string $path): array
    {
        $info = @getimagesize($path);
        $width = is_array($info) ? (int) ($info[0] ?? 0) : 0;
        $height = is_array($info) ? (int) ($info[1] ?? 0) : 0;

        return [
            'width' => $width > 0 ? $width : null,
            'height' => $height > 0 ? $height : null,
            'duration_ms' => null,
            'orientation' => $this->orientation($width, $height),
        ];
    }

    /** @return array{width:?int,height:?int,duration_ms:?int,orientation:?string} */
    private function videoMetadata(string $path): array
    {
        $process = new Process([
            'ffprobe',
            '-v', 'error',
            '-show_entries', 'format=duration',
            '-show_entries', 'stream=codec_type,width,height',
            '-of', 'json',
            $path,
        ]);
        $process->setTimeout(25);
        $process->run();

        if (! $process->isSuccessful()) {
            return [
                'width' => null,
                'height' => null,
                'duration_ms' => null,
                'orientation' => null,
            ];
        }

        $decoded = json_decode($process->getOutput(), true);
        if (! is_array($decoded)) {
            return [
                'width' => null,
                'height' => null,
                'duration_ms' => null,
                'orientation' => null,
            ];
        }

        $width = 0;
        $height = 0;

        foreach (is_array($decoded['streams'] ?? null) ? $decoded['streams'] : [] as $stream) {
            if (($stream['codec_type'] ?? null) === 'video') {
                $width = (int) ($stream['width'] ?? 0);
                $height = (int) ($stream['height'] ?? 0);
                break;
            }
        }

        $duration = (float) ($decoded['format']['duration'] ?? 0);

        return [
            'width' => $width > 0 ? $width : null,
            'height' => $height > 0 ? $height : null,
            'duration_ms' => $duration > 0 ? (int) round($duration * 1000) : null,
            'orientation' => $this->orientation($width, $height),
        ];
    }

    private function orientation(int $width, int $height): ?string
    {
        if ($width <= 0 || $height <= 0) return null;
        if ($height > $width) return 'vertical';
        if ($width > $height) return 'horizontal';

        return 'square';
    }

    /** @return array<string,mixed> */
    private function row(Tenant $tenant, SocialSourceAsset $asset): array
    {
        $metadata = is_array($asset->metadata) ? $asset->metadata : [];
        $profileKey = $asset->asset_type === 'video'
            ? 'video_profile'
            : 'image_profile';
        $analysis = is_array($metadata[$profileKey] ?? null)
            ? $metadata[$profileKey]
            : null;
        $requiredProfileVersion = $asset->asset_type === 'video'
            ? AnalyzeTenantSourceVideo::PROFILE_VERSION
            : AnalyzeTenantSourceImage::PROFILE_VERSION;
        $analysisReady = is_array($analysis)
            && (int) ($analysis['profile_version'] ?? 1) >= $requiredProfileVersion;

        return [
            'id' => $asset->id,
            'uuid' => $asset->uuid,
            'status' => $asset->status,
            'ai_enabled' => $asset->ai_enabled,
            'asset_type' => $asset->asset_type,
            'source_type' => $asset->source_type,
            'source_url' => $asset->source_url,
            'source_synced_at' => $asset->source_synced_at?->toIso8601String(),
            'original_name' => $asset->original_name,
            'mime_type' => $asset->mime_type,
            'bytes' => $asset->bytes,
            'width' => $asset->width,
            'height' => $asset->height,
            'duration_ms' => $asset->duration_ms,
            'orientation' => $asset->orientation,
            'title' => $asset->title,
            'alt_text' => $asset->alt_text,
            'tags' => $asset->tags ?? [],
            'usage_count' => (int) $asset->usage_count,
            'last_used_at' => $asset->last_used_at?->toIso8601String(),
            'analysis_status' => $asset->ai_enabled !== true
                ? 'disabled'
                : ($analysisReady ? 'ready' : 'pending'),
            'analysis' => $analysis,
            'file_url' => '/api/v1/tenants/'.
                rawurlencode($tenant->getRouteKey()).
                '/source-assets/'.$asset->id.'/file',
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
