<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Jobs\AnalyzeTenantSourceVideoJob;
use App\Models\SocialSourceAsset;
use App\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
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
            ->map(fn (SocialSourceAsset $asset): array => $this->row($asset))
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
        ]);

        $file = $request->file('file');
        abort_unless($file !== null && $file->isValid(), 422, 'Invalid media upload.');

        $mime = (string) ($file->getMimeType() ?: $file->getClientMimeType());
        $assetType = str_starts_with($mime, 'video/') ? 'video' : 'image';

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
                ],
            ]);

            if ($asset->asset_type === 'video') {
                AnalyzeTenantSourceVideoJob::dispatch(
                    (int) $tenant->id,
                    (int) $asset->id,
                );
            }

            return response()->json(['data' => $this->row($asset)], 201);
        } catch (\Throwable $exception) {
            Storage::disk('local')->delete($path);

            throw $exception;
        }
    }

    public function destroy(
        Request $request,
        Tenant $tenant,
        SocialSourceAsset $sourceAsset,
    ): JsonResponse {
        $this->ensureCanManage($request, $tenant);
        abort_unless($sourceAsset->tenant_id === $tenant->id, 404);

        $sourceAsset->forceFill(['status' => 'archived'])->save();

        return response()->json(['data' => $this->row($sourceAsset->refresh())]);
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
    private function row(SocialSourceAsset $asset): array
    {
        return [
            'id' => $asset->id,
            'uuid' => $asset->uuid,
            'status' => $asset->status,
            'asset_type' => $asset->asset_type,
            'source_type' => $asset->source_type,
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
