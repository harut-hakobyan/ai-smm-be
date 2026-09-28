<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Jobs\AnalyzeTenantSourceImageJob;
use App\Jobs\AnalyzeTenantSourceVideoJob;
use App\Models\SocialSourceAsset;
use App\Models\Tenant;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;

final class SyncTenantWebsite
{
    private const MAX_PAGES = 80;
    private const MAX_MEDIA = 240;
    private const MAX_HTML_BYTES = 3_000_000;
    private const MAX_IMAGE_BYTES = 30_000_000;
    private const MAX_VIDEO_BYTES = 160_000_000;

    /** @return array<string,mixed> */
    public function sync(Tenant $tenant): array
    {
        $profile = $tenant->businessProfile()->first();
        $website = is_string($profile?->website) ? trim($profile->website) : '';

        if ($website === '') {
            throw new RuntimeException('This workspace does not have a website configured.');
        }

        $root = $this->normalizeUrl($website);
        $this->assertPublicUrl($root);

        $pages = $this->discoverPages($root);
        $mediaCandidates = [];
        $pageErrors = [];

        foreach ($pages as $url) {
            try {
                $response = $this->fetchHtml($url);
                foreach ($this->extractMedia($response->body(), $url) as $candidate) {
                    $mediaCandidates[$candidate['url']] ??= $candidate;
                    if (count($mediaCandidates) >= self::MAX_MEDIA) {
                        break 2;
                    }
                }
            } catch (\Throwable $exception) {
                $pageErrors[] = [
                    'url' => $url,
                    'error' => Str::limit($exception->getMessage(), 240, ''),
                ];
            }
        }

        $created = 0;
        $updated = 0;
        $unchanged = 0;
        $duplicates = 0;
        $rejected = 0;
        $queued = 0;
        $errors = [];

        foreach (array_values($mediaCandidates) as $candidate) {
            try {
                $result = $this->syncMedia($tenant, $candidate);

                $created += $result['created'];
                $updated += $result['updated'];
                $unchanged += $result['unchanged'];
                $duplicates += $result['duplicates'];
                $rejected += $result['rejected'];
                $queued += $result['queued'];
            } catch (\Throwable $exception) {
                $errors[] = [
                    'url' => $candidate['url'],
                    'error' => Str::limit($exception->getMessage(), 240, ''),
                ];
            }
        }

        return [
            'website' => $root,
            'pages_discovered' => count($pages),
            'media_discovered' => count($mediaCandidates),
            'assets_created' => $created,
            'assets_updated' => $updated,
            'assets_unchanged' => $unchanged,
            'duplicate_media' => $duplicates,
            'rejected_media' => $rejected,
            'analysis_queued' => $queued,
            'page_errors' => $pageErrors,
            'media_errors' => $errors,
        ];
    }

    /** @return list<string> */
    private function discoverPages(string $root): array
    {
        $rootHost = $this->canonicalHost((string) parse_url($root, PHP_URL_HOST));
        $queue = [$root];
        $seen = [];
        $pages = [];

        foreach ($this->sitemapUrls($root, $rootHost) as $url) {
            $queue[] = $url;
        }

        while ($queue !== [] && count($pages) < self::MAX_PAGES) {
            $url = array_shift($queue);
            if (! is_string($url) || isset($seen[$url])) {
                continue;
            }

            $seen[$url] = true;

            try {
                $response = $this->fetchHtml($url);
            } catch (\Throwable) {
                continue;
            }

            $pages[] = $url;

            foreach ($this->extractLinks($response->body(), $url, $rootHost) as $link) {
                if (! isset($seen[$link]) && count($queue) < self::MAX_PAGES * 4) {
                    $queue[] = $link;
                }
            }
        }

        return $pages;
    }

    /** @return list<string> */
    private function sitemapUrls(string $root, string $rootHost): array
    {
        $origin = $this->origin($root);
        $sitemaps = [$origin.'/sitemap.xml'];
        $urls = [];

        try {
            $robots = Http::accept('text/plain')
                ->withHeaders(['User-Agent' => 'AI-SMM-Website-Sync/1.0'])
                ->connectTimeout(5)
                ->timeout(8)
                ->get($origin.'/robots.txt');

            if ($robots->successful()) {
                if (preg_match_all('/^\s*Sitemap:\s*(\S+)/im', $robots->body(), $matches)) {
                    foreach ($matches[1] ?? [] as $value) {
                        if (is_string($value)) {
                            $sitemaps[] = trim($value);
                        }
                    }
                }
            }
        } catch (\Throwable) {
            // robots.txt is optional.
        }

        foreach (array_values(array_unique($sitemaps)) as $sitemapUrl) {
            try {
                $sitemapUrl = $this->normalizeUrl($sitemapUrl);
                if ($this->canonicalHost((string) parse_url($sitemapUrl, PHP_URL_HOST)) !== $rootHost) {
                    continue;
                }

                $this->assertPublicUrl($sitemapUrl);

                $response = Http::accept('application/xml,text/xml,*/*')
                    ->withHeaders(['User-Agent' => 'AI-SMM-Website-Sync/1.0'])
                    ->connectTimeout(8)
                    ->timeout(15)
                    ->get($sitemapUrl);

                if (! $response->successful() || strlen($response->body()) > self::MAX_HTML_BYTES) {
                    continue;
                }

                if (! preg_match_all('/<loc>\s*(.*?)\s*<\/loc>/is', $response->body(), $matches)) {
                    continue;
                }

                foreach ($matches[1] ?? [] as $loc) {
                    if (! is_string($loc)) {
                        continue;
                    }

                    $url = $this->normalizeUrl(html_entity_decode(trim($loc), ENT_QUOTES | ENT_HTML5));
                    $host = $this->canonicalHost((string) parse_url($url, PHP_URL_HOST));
                    $path = strtolower((string) parse_url($url, PHP_URL_PATH));

                    if ($host !== $rootHost) {
                        continue;
                    }

                    if (str_ends_with($path, '.xml')) {
                        continue;
                    }

                    if ($this->skipPagePath($path)) {
                        continue;
                    }

                    $urls[] = $url;
                    if (count($urls) >= self::MAX_PAGES - 1) {
                        break 2;
                    }
                }
            } catch (\Throwable) {
                continue;
            }
        }

        return array_values(array_unique($urls));
    }

    private function fetchHtml(string $url): Response
    {
        $current = $url;
        $originHost = $this->canonicalHost((string) parse_url($url, PHP_URL_HOST));

        for ($redirects = 0; $redirects <= 3; $redirects++) {
            $this->assertPublicUrl($current);

            $response = Http::accept('text/html,application/xhtml+xml')
                ->withHeaders(['User-Agent' => 'AI-SMM-Website-Sync/1.0'])
                ->connectTimeout(8)
                ->timeout(18)
                ->withOptions(['allow_redirects' => false])
                ->get($current);

            if ($response->redirect()) {
                if ($redirects >= 3) {
                    throw new RuntimeException('Website exceeded the redirect limit.');
                }

                $location = $response->header('Location');
                if (! is_string($location) || trim($location) === '') {
                    throw new RuntimeException('Website returned an invalid redirect.');
                }

                $next = $this->resolve($current, trim($location));
                if ($next === null) {
                    throw new RuntimeException('Website redirect target is invalid.');
                }

                if ($this->canonicalHost((string) parse_url($next, PHP_URL_HOST)) !== $originHost) {
                    throw new RuntimeException('Cross-domain page redirects are not allowed.');
                }

                $current = $next;
                continue;
            }

            if (! $response->successful()) {
                throw new RuntimeException('Website returned HTTP '.$response->status().'.');
            }

            $type = strtolower((string) $response->header('Content-Type'));
            if ($type !== '' && ! str_contains($type, 'text/html') && ! str_contains($type, 'application/xhtml+xml')) {
                throw new RuntimeException('Website response is not HTML.');
            }

            if (strlen($response->body()) > self::MAX_HTML_BYTES) {
                throw new RuntimeException('Website page exceeds the sync size limit.');
            }

            return $response;
        }

        throw new RuntimeException('Website redirect handling failed.');
    }

    /**
     * @return list<array{url:string,page_url:string,title:?string,alt_text:?string,kind:string}>
     */
    private function extractMedia(string $html, string $pageUrl): array
    {
        $results = [];

        if (preg_match_all('/<img\b[^>]*>/i', $html, $matches)) {
            foreach ($matches[0] ?? [] as $tag) {
                if (! is_string($tag)) {
                    continue;
                }

                $src = $this->bestSrcset(
                        $this->attribute($tag, 'srcset')
                            ?? $this->attribute($tag, 'data-srcset'),
                    )
                    ?? $this->attribute($tag, 'data-src')
                    ?? $this->attribute($tag, 'data-lazy-src')
                    ?? $this->attribute($tag, 'src');

                $url = $src ? $this->resolve($pageUrl, $src) : null;
                if ($url === null || $this->skipMediaUrl($url)) {
                    continue;
                }

                $results[] = [
                    'url' => $url,
                    'page_url' => $pageUrl,
                    'title' => $this->cleanNullable($this->attribute($tag, 'title')),
                    'alt_text' => $this->cleanNullable($this->attribute($tag, 'alt')),
                    'kind' => 'image',
                ];
            }
        }

        if (preg_match_all('/<video\b[^>]*>/i', $html, $matches)) {
            foreach ($matches[0] ?? [] as $tag) {
                if (! is_string($tag)) {
                    continue;
                }

                $src = $this->attribute($tag, 'src');
                $url = $src ? $this->resolve($pageUrl, $src) : null;
                if ($url !== null && ! $this->skipMediaUrl($url)) {
                    $results[] = [
                        'url' => $url,
                        'page_url' => $pageUrl,
                        'title' => null,
                        'alt_text' => null,
                        'kind' => 'video',
                    ];
                }

                $poster = $this->attribute($tag, 'poster');
                $posterUrl = $poster ? $this->resolve($pageUrl, $poster) : null;
                if ($posterUrl !== null && ! $this->skipMediaUrl($posterUrl)) {
                    $results[] = [
                        'url' => $posterUrl,
                        'page_url' => $pageUrl,
                        'title' => null,
                        'alt_text' => null,
                        'kind' => 'image',
                    ];
                }
            }
        }

        if (preg_match_all('/<source\b[^>]*>/i', $html, $matches)) {
            foreach ($matches[0] ?? [] as $tag) {
                if (! is_string($tag)) {
                    continue;
                }

                $type = strtolower((string) ($this->attribute($tag, 'type') ?? ''));
                $src = $this->bestSrcset($this->attribute($tag, 'srcset'))
                    ?? $this->attribute($tag, 'src');
                $url = $src ? $this->resolve($pageUrl, $src) : null;

                if ($url === null || $this->skipMediaUrl($url)) {
                    continue;
                }

                $mime = $type !== '' ? $type : ($this->mimeFromUrl($url) ?? '');
                $kind = str_starts_with($mime, 'image/') ? 'image'
                    : (str_starts_with($mime, 'video/') ? 'video' : null);

                if ($kind === null) {
                    continue;
                }

                $results[] = [
                    'url' => $url,
                    'page_url' => $pageUrl,
                    'title' => null,
                    'alt_text' => null,
                    'kind' => $kind,
                ];
            }
        }

        if (preg_match_all('/<meta\b[^>]*(?:property|name)\s*=\s*(["\'])(?:og:image|og:video|twitter:image)\1[^>]*>/i', $html, $matches)) {
            foreach ($matches[0] ?? [] as $tag) {
                if (! is_string($tag)) {
                    continue;
                }

                $content = $this->attribute($tag, 'content');
                $url = $content ? $this->resolve($pageUrl, $content) : null;
                if ($url === null || $this->skipMediaUrl($url)) {
                    continue;
                }

                $property = strtolower((string) (
                    $this->attribute($tag, 'property')
                    ?? $this->attribute($tag, 'name')
                    ?? ''
                ));

                $results[] = [
                    'url' => $url,
                    'page_url' => $pageUrl,
                    'title' => null,
                    'alt_text' => null,
                    'kind' => str_contains($property, 'video') ? 'video' : 'image',
                ];
            }
        }

        if (preg_match_all('/url\(\s*(["\']?)([^)"\']+)\1\s*\)/i', $html, $matches)) {
            foreach ($matches[2] ?? [] as $rawUrl) {
                if (! is_string($rawUrl)) {
                    continue;
                }

                $url = $this->resolve($pageUrl, html_entity_decode(trim($rawUrl), ENT_QUOTES | ENT_HTML5));
                if ($url === null || $this->skipMediaUrl($url)) {
                    continue;
                }

                $mime = $this->mimeFromUrl($url);
                if (! is_string($mime) || ! str_starts_with($mime, 'image/')) {
                    continue;
                }

                $results[] = [
                    'url' => $url,
                    'page_url' => $pageUrl,
                    'title' => null,
                    'alt_text' => null,
                    'kind' => 'image',
                ];
            }
        }

        $unique = [];
        foreach ($results as $result) {
            $unique[$result['url']] ??= $result;
        }

        return array_values($unique);
    }

    /** @return list<string> */
    private function extractLinks(string $html, string $base, string $rootHost): array
    {
        preg_match_all('/href\s*=\s*["\']([^"\']+)["\']/i', $html, $matches);

        $urls = [];
        foreach ($matches[1] ?? [] as $href) {
            if (! is_string($href)) {
                continue;
            }

            $url = $this->resolve($base, html_entity_decode(trim($href), ENT_QUOTES | ENT_HTML5));
            if ($url === null) {
                continue;
            }

            if ($this->canonicalHost((string) parse_url($url, PHP_URL_HOST)) !== $rootHost) {
                continue;
            }

            $path = strtolower((string) parse_url($url, PHP_URL_PATH));
            if ($this->skipPagePath($path)) {
                continue;
            }

            $urls[] = $url;
        }

        return array_values(array_unique($urls));
    }

    /** @param array{url:string,page_url:string,title:?string,alt_text:?string,kind:string} $candidate */
    private function syncMedia(Tenant $tenant, array $candidate): array
    {
        $url = $candidate['url'];
        $this->assertPublicUrl($url);

        $response = $this->fetchMedia($url);

        if (! $response->successful()) {
            throw new RuntimeException('Media returned HTTP '.$response->status().'.');
        }

        $body = $response->body();
        $bytes = strlen($body);
        $mime = strtolower(trim(explode(';', (string) $response->header('Content-Type'))[0] ?? ''));

        if ($mime === '' || $mime === 'application/octet-stream') {
            $mime = $this->mimeFromUrl($url) ?? '';
        }

        $assetType = str_starts_with($mime, 'video/') ? 'video'
            : (str_starts_with($mime, 'image/') ? 'image' : null);

        if ($assetType === null || ! $this->supportedMime($mime)) {
            return $this->result(rejected: 1);
        }

        $maxBytes = $assetType === 'video'
            ? self::MAX_VIDEO_BYTES
            : self::MAX_IMAGE_BYTES;

        if ($bytes <= 0 || $bytes > $maxBytes) {
            return $this->result(rejected: 1);
        }

        $sourceKey = hash('sha256', $this->normalizeMediaKey($url));
        $sourceHash = hash('sha256', $body);

        $existing = SocialSourceAsset::query()
            ->where('tenant_id', $tenant->id)
            ->where('source_type', 'website')
            ->where('source_key', $sourceKey)
            ->first();

        if ($existing && $existing->status === 'archived') {
            return $this->result(unchanged: 1);
        }

        $sameContent = SocialSourceAsset::query()
            ->where('tenant_id', $tenant->id)
            ->where('source_type', 'website')
            ->where('source_hash', $sourceHash)
            ->where('status', 'active')
            ->first();

        if ($sameContent && $sameContent->source_key !== $sourceKey) {
            $metadata = is_array($sameContent->metadata) ? $sameContent->metadata : [];
            $sourceUrls = collect($metadata['source_urls'] ?? [])
                ->filter('is_string')
                ->push($url)
                ->unique()
                ->take(20)
                ->values()
                ->all();

            $sameContent->forceFill([
                'source_synced_at' => now(),
                'metadata' => [
                    ...$metadata,
                    'source_urls' => $sourceUrls,
                    'last_seen_page_url' => $candidate['page_url'],
                    'website_synced_at' => now()->toIso8601String(),
                ],
            ])->save();

            return $this->result(duplicates: 1);
        }

        if ($existing && $existing->source_hash === $sourceHash && $existing->status === 'active') {
            $metadata = is_array($existing->metadata) ? $existing->metadata : [];
            $existing->forceFill([
                'source_synced_at' => now(),
                'metadata' => [
                    ...$metadata,
                    'last_seen_page_url' => $candidate['page_url'],
                    'website_synced_at' => now()->toIso8601String(),
                ],
            ])->save();

            return $this->result(unchanged: 1);
        }

        $extension = $this->extensionForMime($mime);
        if ($extension === null) {
            return $this->result(rejected: 1);
        }

        $uuid = $existing?->uuid ?: (string) Str::uuid();
        $directory = 'tenants/'.$tenant->id.'/source-assets/'.$uuid;
        $path = $directory.'/source.'.$extension;

        if ($existing && $existing->path !== $path) {
            Storage::disk($existing->disk)->delete($existing->path);
        }

        Storage::disk('local')->put($path, $body);

        $metadataInfo = $assetType === 'image'
            ? $this->imageMetadata(Storage::disk('local')->path($path))
            : $this->videoMetadata(Storage::disk('local')->path($path));

        if ($assetType === 'image'
            && ($metadataInfo['width'] ?? 0) > 0
            && ($metadataInfo['height'] ?? 0) > 0
            && max((int) $metadataInfo['width'], (int) $metadataInfo['height']) < 320) {
            Storage::disk('local')->delete($path);

            return $this->result(rejected: 1);
        }

        $baseMetadata = $existing && is_array($existing->metadata)
            ? $existing->metadata
            : [];

        unset($baseMetadata['image_profile'], $baseMetadata['video_profile']);

        $values = [
            'tenant_id' => $tenant->id,
            'status' => 'active',
            'ai_enabled' => true,
            'asset_type' => $assetType,
            'source_type' => 'website',
            'source_url' => $url,
            'source_key' => $sourceKey,
            'source_hash' => $sourceHash,
            'source_synced_at' => now(),
            'disk' => 'local',
            'path' => $path,
            'original_name' => mb_substr(basename((string) parse_url($url, PHP_URL_PATH)) ?: 'website-media.'.$extension, 0, 255),
            'mime_type' => $mime,
            'bytes' => $bytes,
            'width' => $metadataInfo['width'],
            'height' => $metadataInfo['height'],
            'duration_ms' => $metadataInfo['duration_ms'],
            'orientation' => $metadataInfo['orientation'],
            'title' => $candidate['title'],
            'alt_text' => $candidate['alt_text'],
            'metadata' => [
                ...$baseMetadata,
                'website_page_url' => $candidate['page_url'],
                'website_source_url' => $url,
                'source_urls' => [$url],
                'website_synced_at' => now()->toIso8601String(),
            ],
            'usage_count' => (int) ($existing?->usage_count ?? 0),
        ];

        if ($existing) {
            $existing->forceFill($values)->save();
            $asset = $existing->refresh();
            $updated = 1;
            $created = 0;
        } else {
            $asset = SocialSourceAsset::query()->create([
                'uuid' => $uuid,
                'created_by_user_id' => null,
                ...$values,
            ]);
            $updated = 0;
            $created = 1;
        }

        $this->queueAnalysis($asset);

        return $this->result(created: $created, updated: $updated, queued: 1);
    }

    private function queueAnalysis(SocialSourceAsset $asset): void
    {
        if ($asset->asset_type === 'video') {
            AnalyzeTenantSourceVideoJob::dispatch((int) $asset->tenant_id, (int) $asset->id);
            return;
        }

        AnalyzeTenantSourceImageJob::dispatch((int) $asset->tenant_id, (int) $asset->id);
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
            return ['width' => null, 'height' => null, 'duration_ms' => null, 'orientation' => null];
        }

        $decoded = json_decode($process->getOutput(), true);

        if (! is_array($decoded)) {
            return ['width' => null, 'height' => null, 'duration_ms' => null, 'orientation' => null];
        }

        $width = 0;
        $height = 0;
        foreach ($decoded['streams'] ?? [] as $stream) {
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

    private function fetchMedia(string $url): Response
    {
        $current = $url;

        for ($redirects = 0; $redirects <= 4; $redirects++) {
            $this->assertPublicUrl($current);

            $response = Http::accept('*/*')
                ->withHeaders(['User-Agent' => 'AI-SMM-Website-Sync/1.0'])
                ->connectTimeout(8)
                ->timeout(35)
                ->withOptions(['allow_redirects' => false])
                ->get($current);

            if (! $response->redirect()) {
                return $response;
            }

            if ($redirects >= 4) {
                throw new RuntimeException('Media exceeded the redirect limit.');
            }

            $location = $response->header('Location');
            if (! is_string($location) || trim($location) === '') {
                throw new RuntimeException('Media returned a redirect without a Location header.');
            }

            $next = $this->resolve($current, trim($location));
            if ($next === null) {
                throw new RuntimeException('Media returned an invalid redirect target.');
            }

            $this->assertPublicUrl($next);
            $current = $next;
        }

        throw new RuntimeException('Media redirect handling failed.');
    }

    private function supportedMime(string $mime): bool
    {
        return in_array($mime, [
            'image/jpeg',
            'image/png',
            'image/webp',
            'video/mp4',
            'video/quicktime',
            'video/webm',
        ], true);
    }

    private function extensionForMime(string $mime): ?string
    {
        return match ($mime) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'video/mp4' => 'mp4',
            'video/quicktime' => 'mov',
            'video/webm' => 'webm',
            default => null,
        };
    }

    private function mimeFromUrl(string $url): ?string
    {
        $path = strtolower((string) parse_url($url, PHP_URL_PATH));

        return match (pathinfo($path, PATHINFO_EXTENSION)) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            'mp4', 'm4v' => 'video/mp4',
            'mov' => 'video/quicktime',
            'webm' => 'video/webm',
            default => null,
        };
    }

    private function attribute(string $tag, string $name): ?string
    {
        $name = preg_quote($name, '/');
        if (preg_match('/\b'.$name.'\s*=\s*(["\'])(.*?)\1/is', $tag, $match) === 1) {
            return html_entity_decode(trim($match[2]), ENT_QUOTES | ENT_HTML5);
        }

        return null;
    }

    private function bestSrcset(?string $srcset): ?string
    {
        if (! is_string($srcset) || trim($srcset) === '') {
            return null;
        }

        $candidates = array_values(array_filter(array_map(
            static fn (string $candidate): string => trim($candidate),
            explode(',', $srcset),
        )));

        if ($candidates === []) {
            return null;
        }

        $best = end($candidates);
        if (! is_string($best) || $best === '') {
            return null;
        }

        return trim(explode(' ', $best)[0] ?? '');
    }

    private function cleanNullable(?string $value): ?string
    {
        if (! is_string($value)) return null;
        $value = trim(preg_replace('/\s+/u', ' ', strip_tags($value)) ?? $value);

        return $value !== '' ? mb_substr($value, 0, 1000) : null;
    }

    private function skipPagePath(string $path): bool
    {
        if (preg_match('/\.(?:jpg|jpeg|png|gif|webp|svg|ico|css|js|json|xml|pdf|zip|rar|mp4|mov|webm|woff2?|ttf|eot)$/i', $path)) {
            return true;
        }

        return preg_match('#/(?:login|signin|admin|cart|checkout|account)(?:/|$)#i', $path) === 1;
    }

    private function skipMediaUrl(string $url): bool
    {
        $path = strtolower((string) parse_url($url, PHP_URL_PATH));

        return $path === ''
            || str_ends_with($path, '.svg')
            || str_ends_with($path, '.ico')
            || str_starts_with($url, 'data:');
    }

    private function resolve(string $base, string $href): ?string
    {
        $href = trim($href);
        if ($href === '' || str_starts_with($href, '#') || preg_match('/^(?:mailto|tel|javascript|data):/i', $href)) {
            return null;
        }

        if (filter_var($href, FILTER_VALIDATE_URL)) {
            try {
                return $this->normalizeUrl($href);
            } catch (\Throwable) {
                return null;
            }
        }

        $parts = parse_url($base);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        $origin = $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');

        if (str_starts_with($href, '//')) {
            return $this->normalizeUrl($parts['scheme'].':'.$href);
        }

        if (str_starts_with($href, '/')) {
            return $this->normalizeUrl($origin.$href);
        }

        $path = (string) ($parts['path'] ?? '/');
        $directory = rtrim(str_replace('\\', '/', dirname($path)), '/');

        return $this->normalizeUrl($origin.($directory !== '' ? $directory : '').'/'.$href);
    }

    private function normalizeUrl(string $url): string
    {
        $parts = parse_url(trim($url));
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            throw new RuntimeException('Website URL is invalid.');
        }

        $scheme = strtolower((string) $parts['scheme']);
        $host = strtolower((string) $parts['host']);
        $port = isset($parts['port']) ? (int) $parts['port'] : null;

        if (! in_array($scheme, ['http', 'https'], true)) {
            throw new RuntimeException('Only HTTP and HTTPS URLs can be synced.');
        }

        if ($port !== null && ! in_array($port, [80, 443], true)) {
            throw new RuntimeException('Custom website ports are not allowed.');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new RuntimeException('Website URLs with credentials are not allowed.');
        }

        $path = preg_replace('#/+#', '/', (string) ($parts['path'] ?? '/')) ?: '/';
        $query = isset($parts['query']) && $parts['query'] !== ''
            ? '?'.$parts['query']
            : '';

        return $scheme.'://'.$host.($port ? ':'.$port : '').$path.$query;
    }

    private function normalizeMediaKey(string $url): string
    {
        $parts = parse_url($url);
        if (! is_array($parts)) return $url;

        return strtolower((string) ($parts['scheme'] ?? 'https'))
            .'://'.strtolower((string) ($parts['host'] ?? ''))
            .(string) ($parts['path'] ?? '/')
            .(isset($parts['query']) ? '?'.$parts['query'] : '');
    }

    private function origin(string $url): string
    {
        $parts = parse_url($url);

        return (string) $parts['scheme'].'://'.(string) $parts['host']
            .(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    private function canonicalHost(string $host): string
    {
        $host = strtolower(trim($host));

        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }

    private function assertPublicUrl(string $url): void
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        if ($host === '' || $host === 'localhost' || str_ends_with(strtolower($host), '.local')) {
            throw new RuntimeException('Website host is not allowed.');
        }

        $ips = [];
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $ips[] = $host;
        } else {
            foreach (dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $record) {
                $ip = $record['ip'] ?? $record['ipv6'] ?? null;
                if (is_string($ip)) {
                    $ips[] = $ip;
                }
            }
        }

        if ($ips === []) {
            throw new RuntimeException('Website host did not resolve.');
        }

        foreach (array_unique($ips) as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                throw new RuntimeException('Website resolves to a private or reserved network.');
            }
        }
    }

    /** @return array{created:int,updated:int,unchanged:int,duplicates:int,rejected:int,queued:int} */
    private function result(
        int $created = 0,
        int $updated = 0,
        int $unchanged = 0,
        int $duplicates = 0,
        int $rejected = 0,
        int $queued = 0,
    ): array {
        return compact('created', 'updated', 'unchanged', 'duplicates', 'rejected', 'queued');
    }
}
