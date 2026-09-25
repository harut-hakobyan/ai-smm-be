<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialMediaItem;
use App\Models\Tenant;
use App\Jobs\AnalyzeTenantSourceImageJob;
use App\Jobs\AnalyzeTenantSourceVideoJob;
use App\Models\SocialSourceAsset;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;

final class ImportInstagramMediaToTenantLibrary
{
    public function import(Tenant $tenant, SocialMediaItem $media): ?SocialSourceAsset
    {
        if ($media->tenant_id !== $tenant->id || $media->platform !== 'instagram') {
            throw new RuntimeException('Instagram media does not belong to this tenant.');
        }

        $existing = SocialSourceAsset::query()
            ->where('tenant_id', $tenant->id)
            ->where('source_type', 'instagram_import')
            ->where('metadata->instagram_media_item_id', $media->id)
            ->first();

        if ($existing) {
            return $existing;
        }

        $url = $this->sourceUrl($media);
        if ($url === null || ! $this->allowedRemoteUrl($url)) {
            return null;
        }

        $tmp = tempnam(sys_get_temp_dir(), 'tenant-media-');
        if ($tmp === false) {
            throw new RuntimeException('Unable to create temporary tenant-media file.');
        }

        try {
            $response = Http::withOptions(['sink' => $tmp])
                ->connectTimeout(10)
                ->timeout(90)
                ->retry(2, 500, throw: false)
                ->get($url);

            if (! $response->successful() || ! is_file($tmp)) {
                return null;
            }

            $bytes = filesize($tmp);
            if (! is_int($bytes) || $bytes < 1024 || $bytes > 180 * 1024 * 1024) {
                return null;
            }

            $sha256 = hash_file('sha256', $tmp);
            if (! is_string($sha256) || $sha256 === '') {
                return null;
            }

            $duplicate = SocialSourceAsset::query()
                ->where('tenant_id', $tenant->id)
                ->where('metadata->sha256', $sha256)
                ->first();

            if ($duplicate) {
                return $duplicate;
            }

            $kind = $this->isVideo($media) ? 'video' : 'image';
            $meta = $kind === 'video'
                ? $this->videoMetadata($tmp)
                : $this->imageMetadata($tmp);

            if ($meta === null) {
                return null;
            }

            $extension = $this->extension((string) $meta['mime_type']);
            $uuid = (string) Str::uuid();
            $path = sprintf(
                'tenants/%d/library/%s/%s.%s',
                $tenant->id,
                $kind,
                $uuid,
                $extension,
            );

            $stream = fopen($tmp, 'rb');
            if (! is_resource($stream)) {
                throw new RuntimeException('Unable to open imported Instagram media.');
            }

            try {
                if (! Storage::disk('local')->put($path, $stream)) {
                    throw new RuntimeException('Unable to persist imported tenant media.');
                }
            } finally {
                fclose($stream);
            }

            try {
                $asset = SocialSourceAsset::query()->create([
                    'uuid' => $uuid,
                    'tenant_id' => $tenant->id,
                    'created_by_user_id' => null,
                    'status' => 'active',
                    'ai_enabled' => true,
                    'asset_type' => $kind,
                    'source_type' => 'instagram_import',
                    'disk' => 'local',
                    'path' => $path,
                    'original_name' => 'instagram-'.$media->external_id.'.'.$extension,
                    'mime_type' => $meta['mime_type'],
                    'bytes' => $bytes,
                    'width' => $meta['width'] ?? null,
                    'height' => $meta['height'] ?? null,
                    'duration_ms' => $meta['duration_ms'] ?? null,
                    'orientation' => $meta['orientation'] ?? null,
                    'title' => null,
                    'alt_text' => $media->caption
                        ? mb_substr(trim((string) $media->caption), 0, 1000)
                        : null,
                    'tags' => [],
                    'metadata' => [
                        'sha256' => $sha256,
                        'instagram_media_item_id' => $media->id,
                        'instagram_external_id' => $media->external_id,
                        'media_type' => $media->media_type,
                        'media_product_type' => $media->media_product_type,
                        'permalink' => $media->permalink,
                        'published_at' => $media->published_at?->toIso8601String(),
                        'imported_at' => now()->toIso8601String(),
                    ],
                ]);

                if ($asset->asset_type === 'video') {
                    AnalyzeTenantSourceVideoJob::dispatch(
                        (int) $tenant->id,
                        (int) $asset->id,
                    );
                } else {
                    AnalyzeTenantSourceImageJob::dispatch(
                        (int) $tenant->id,
                        (int) $asset->id,
                    );
                }

                return $asset;
            } catch (\Throwable $exception) {
                Storage::disk('local')->delete($path);
                throw $exception;
            }
        } finally {
            @unlink($tmp);
        }
    }

    private function sourceUrl(SocialMediaItem $media): ?string
    {
        $candidate = $media->media_url ?: $media->thumbnail_url;

        return is_string($candidate) && trim($candidate) !== ''
            ? trim($candidate)
            : null;
    }

    private function isVideo(SocialMediaItem $media): bool
    {
        return strtoupper((string) $media->media_type) === 'VIDEO'
            || strtoupper((string) $media->media_product_type) === 'REELS';
    }

    private function allowedRemoteUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ($parts['scheme'] ?? null) !== 'https') {
            return false;
        }

        $host = mb_strtolower((string) ($parts['host'] ?? ''));
        if ($host === '') {
            return false;
        }

        foreach (['instagram.com', 'cdninstagram.com', 'fbcdn.net'] as $suffix) {
            if ($host === $suffix || str_ends_with($host, '.'.$suffix)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string,mixed>|null */
    private function imageMetadata(string $path): ?array
    {
        $bytes = file_get_contents($path);
        if (! is_string($bytes) || $bytes === '') {
            return null;
        }

        $info = @getimagesizefromstring($bytes);
        if (! is_array($info) || ! is_string($info['mime'] ?? null)) {
            return null;
        }

        $mime = (string) $info['mime'];
        if (! in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            return null;
        }

        $width = (int) ($info[0] ?? 0);
        $height = (int) ($info[1] ?? 0);

        return [
            'mime_type' => $mime,
            'width' => $width,
            'height' => $height,
            'duration_ms' => null,
            'orientation' => $this->orientation($width, $height),
        ];
    }

    /** @return array<string,mixed>|null */
    private function videoMetadata(string $path): ?array
    {
        $process = new Process([
            'ffprobe',
            '-v', 'error',
            '-show_entries', 'format=duration,format_name',
            '-show_entries', 'stream=codec_type,width,height',
            '-of', 'json',
            $path,
        ]);
        $process->setTimeout(25);
        $process->run();

        if (! $process->isSuccessful()) {
            return null;
        }

        $decoded = json_decode($process->getOutput(), true);
        if (! is_array($decoded)) {
            return null;
        }

        $width = null;
        $height = null;

        foreach (is_array($decoded['streams'] ?? null) ? $decoded['streams'] : [] as $stream) {
            if (($stream['codec_type'] ?? null) === 'video') {
                $width = (int) ($stream['width'] ?? 0);
                $height = (int) ($stream['height'] ?? 0);
                break;
            }
        }

        $duration = (float) ($decoded['format']['duration'] ?? 0);

        return [
            'mime_type' => 'video/mp4',
            'width' => $width ?: null,
            'height' => $height ?: null,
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

    private function extension(string $mime): string
    {
        return match ($mime) {
            'image/png' => 'png',
            'image/webp' => 'webp',
            'video/mp4' => 'mp4',
            default => 'jpg',
        };
    }
}
