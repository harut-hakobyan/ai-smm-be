<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\BusinessKnowledgeItem;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

final class ImportWebsiteKnowledgeCandidates
{
    private const MAX_PAGES = 80;
    private const MAX_BYTES = 2_000_000;
    private const MAX_CONTENT = 5000;

    /** @return array<string,mixed> */
    public function import(Tenant $tenant, ?User $user = null): array
    {
        $profile = $tenant->businessProfile()->first();
        $website = is_string($profile?->website) ? trim($profile->website) : '';

        if ($website === '') {
            throw new RuntimeException('This workspace does not have a website configured.');
        }

        $root = $this->normalizeUrl($website);
        $this->assertPublicUrl($root);

        $host = strtolower((string) parse_url($root, PHP_URL_HOST));

        $home = $this->fetch($root);
        $homeHtml = $home->body();
        $urls = $this->discoverUrls($root, $homeHtml, $host);

        $created = 0;
        $updated = 0;
        $preserved = 0;
        $scanned = 0;
        $errors = [];

        foreach ($urls as $index => $url) {
            try {
                $response = $index === 0 ? $home : $this->fetch($url);
                $page = $this->extract($response->body(), $url);

                if ($page['content'] === '') {
                    continue;
                }

                $scanned++;
                $existing = BusinessKnowledgeItem::query()
                    ->where('tenant_id', $tenant->id)
                    ->where('source_type', 'website')
                    ->where('source_url', $url)
                    ->latest('id')
                    ->first();

                if ($existing?->verified_at !== null) {
                    $preserved++;
                    continue;
                }

                $values = [
                    'kind' => $this->kind($url, $page['title']),
                    'title' => $page['title'],
                    'content' => $page['content'],
                    'language' => null,
                    'metadata' => [
                        'content_hash' => hash('sha256', $page['content']),
                        'imported_at' => now()->toIso8601String(),
                        'page_title' => $page['title'],
                    ],
                    'source_type' => 'website',
                    'source_url' => $url,
                    'active' => false,
                    'verified_at' => null,
                    'updated_by_user_id' => $user?->id,
                ];

                if ($existing) {
                    $existing->forceFill($values)->save();
                    $updated++;
                } else {
                    BusinessKnowledgeItem::query()->create([
                        'tenant_id' => $tenant->id,
                        ...$values,
                        'created_by_user_id' => $user?->id,
                    ]);
                    $created++;
                }
            } catch (\Throwable $exception) {
                $errors[] = [
                    'url' => $url,
                    'error' => Str::limit($exception->getMessage(), 240, ''),
                ];
            }
        }

        return [
            'website' => $root,
            'pages_discovered' => count($urls),
            'pages_scanned' => $scanned,
            'candidates_created' => $created,
            'candidates_updated' => $updated,
            'verified_preserved' => $preserved,
            'errors' => $errors,
        ];
    }

    private function fetch(string $url): Response
    {
        $current = $url;
        $originHost = $this->canonicalHost(
            (string) parse_url($url, PHP_URL_HOST),
        );

        for ($redirects = 0; $redirects <= 3; $redirects++) {
            $this->assertPublicUrl($current);

            $response = Http::accept('text/html,application/xhtml+xml')
                ->withHeaders([
                    'User-Agent' => 'AI-SMM-Knowledge-Importer/1.0',
                ])
                ->connectTimeout(8)
                ->timeout(15)
                ->withOptions(['allow_redirects' => false])
                ->get($current);

            if ($response->redirect()) {
                if ($redirects >= 3) {
                    throw new RuntimeException('Website exceeded the redirect limit.');
                }

                $location = $response->header('Location');
                if (! is_string($location) || trim($location) === '') {
                    throw new RuntimeException('Website returned a redirect without a Location header.');
                }

                $next = $this->resolve($current, trim($location));
                if ($next === null) {
                    throw new RuntimeException('Website returned an invalid redirect target.');
                }

                $nextHost = $this->canonicalHost(
                    (string) parse_url($next, PHP_URL_HOST),
                );

                if ($nextHost !== $originHost) {
                    throw new RuntimeException('Cross-domain website redirects are not allowed.');
                }

                $this->assertPublicUrl($next);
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

            $body = $response->body();
            if (strlen($body) > self::MAX_BYTES) {
                throw new RuntimeException('Website page exceeds the importer size limit.');
            }

            return $response;
        }

        throw new RuntimeException('Website redirect handling failed.');
    }

    private function canonicalHost(string $host): string
    {
        $host = strtolower(trim($host));

        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }

    /** @return array{title:string,content:string} */
    private function extract(string $html, string $url): array
    {
        $title = '';
        if (preg_match('/<title[^>]*>(.*?)<\/title>/is', $html, $match) === 1) {
            $title = $this->cleanText($match[1]);
        }

        if ($title === '' && preg_match('/<h1[^>]*>(.*?)<\/h1>/is', $html, $match) === 1) {
            $title = $this->cleanText($match[1]);
        }

        if ($title === '') {
            $path = trim((string) parse_url($url, PHP_URL_PATH), '/');
            $title = $path !== '' ? str_replace(['-', '_'], ' ', basename($path)) : 'Website home';
        }

        $html = preg_replace(
            '/<(script|style|noscript|svg|template)[^>]*>.*?<\/\1>/is',
            ' ',
            $html,
        ) ?? $html;

        $content = $this->cleanText(strip_tags($html));
        $content = mb_substr($content, 0, self::MAX_CONTENT);

        return [
            'title' => mb_substr($title, 0, 191),
            'content' => $content,
        ];
    }

    /** @return list<string> */
    private function discoverUrls(string $root, string $homeHtml, string $host): array
    {
        $urls = [$root];
        $seen = [$root => true];
        $queue = [
            ...$this->sitemapUrls($root, $host),
            ...$this->links($homeHtml, $root, $host),
        ];

        while ($queue !== [] && count($urls) < self::MAX_PAGES) {
            $url = array_shift($queue);
            if (! is_string($url) || isset($seen[$url])) {
                continue;
            }

            $seen[$url] = true;
            $urls[] = $url;

            if (count($urls) >= self::MAX_PAGES) {
                break;
            }

            try {
                $response = $this->fetch($url);
                foreach ($this->links($response->body(), $url, $host) as $child) {
                    if (! isset($seen[$child]) && count($queue) < self::MAX_PAGES * 4) {
                        $queue[] = $child;
                    }
                }
            } catch (\Throwable) {
                // Import processing below records fetch failures with page context.
            }
        }

        return array_values(array_unique($urls));
    }

    /** @return list<string> */
    private function sitemapUrls(string $root, string $host): array
    {
        $parts = parse_url($root);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return [];
        }

        $origin = $parts['scheme'].'://'.$parts['host'].
            (isset($parts['port']) ? ':'.$parts['port'] : '');
        $candidates = [$origin.'/sitemap.xml'];
        $urls = [];

        try {
            $robots = Http::accept('text/plain')
                ->withHeaders(['User-Agent' => 'AI-SMM-Knowledge-Importer/1.0'])
                ->connectTimeout(5)
                ->timeout(8)
                ->get($origin.'/robots.txt');

            if ($robots->successful()
                && preg_match_all('/^\\s*Sitemap:\\s*(\\S+)/im', $robots->body(), $matches)) {
                foreach ($matches[1] ?? [] as $candidate) {
                    if (is_string($candidate)) {
                        $candidates[] = trim($candidate);
                    }
                }
            }
        } catch (\Throwable) {
            // robots.txt is optional.
        }

        foreach (array_values(array_unique($candidates)) as $candidate) {
            try {
                $candidate = $this->normalizeUrl($candidate);
                if (strtolower((string) parse_url($candidate, PHP_URL_HOST)) !== $host) {
                    continue;
                }

                $this->assertPublicUrl($candidate);

                $response = Http::accept('application/xml,text/xml,*/*')
                    ->withHeaders(['User-Agent' => 'AI-SMM-Knowledge-Importer/1.0'])
                    ->connectTimeout(8)
                    ->timeout(15)
                    ->get($candidate);

                if (! $response->successful()
                    || strlen($response->body()) > self::MAX_BYTES
                    || ! preg_match_all('/<loc>\\s*(.*?)\\s*<\\/loc>/is', $response->body(), $matches)) {
                    continue;
                }

                foreach ($matches[1] ?? [] as $loc) {
                    if (! is_string($loc)) {
                        continue;
                    }

                    $url = $this->normalizeUrl(
                        html_entity_decode(trim($loc), ENT_QUOTES | ENT_HTML5),
                    );

                    if (strtolower((string) parse_url($url, PHP_URL_HOST)) !== $host) {
                        continue;
                    }

                    $path = strtolower((string) parse_url($url, PHP_URL_PATH));
                    if (str_ends_with($path, '.xml')
                        || preg_match('/\\.(?:jpg|jpeg|png|gif|webp|svg|ico|css|js|json|pdf|zip|rar|mp4|mov|webm|woff2?|ttf|eot)$/i', $path)
                        || preg_match('#/(?:login|signin|admin|cart|checkout|account)(?:/|$)#i', $path)) {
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

    /** @return list<string> */
    private function links(string $html, string $root, string $host): array
    {
        preg_match_all('/href\s*=\s*["\']([^"\']+)["\']/i', $html, $matches);

        $urls = [];
        foreach ($matches[1] ?? [] as $href) {
            if (! is_string($href)) {
                continue;
            }

            $url = $this->resolve($root, html_entity_decode(trim($href), ENT_QUOTES | ENT_HTML5));
            if ($url === null) {
                continue;
            }

            if (strtolower((string) parse_url($url, PHP_URL_HOST)) !== $host) {
                continue;
            }

            $path = strtolower((string) parse_url($url, PHP_URL_PATH));
            if (preg_match('/\.(?:jpg|jpeg|png|gif|webp|svg|ico|css|js|json|xml|pdf|zip|rar|mp4|mov|webm|woff2?|ttf|eot)$/i', $path)) {
                continue;
            }

            if (preg_match('#/(?:login|signin|admin|cart|checkout|account)(?:/|$)#i', $path)) {
                continue;
            }

            $urls[] = $url;
        }

        $urls = array_values(array_unique($urls));

        usort($urls, static function (string $a, string $b): int {
            $score = static function (string $url): int {
                $path = strtolower((string) parse_url($url, PHP_URL_PATH));
                $priority = ['tour', 'service', 'product', 'about', 'faq', 'contact', 'price', 'offer'];
                foreach ($priority as $index => $needle) {
                    if (str_contains($path, $needle)) {
                        return 100 - $index;
                    }
                }

                return max(0, 50 - substr_count(trim($path, '/'), '/'));
            };

            return $score($b) <=> $score($a);
        });

        return $urls;
    }

    private function resolve(string $base, string $href): ?string
    {
        if ($href === '' || str_starts_with($href, '#')) {
            return null;
        }

        if (preg_match('/^(?:mailto|tel|javascript|data):/i', $href)) {
            return null;
        }

        if (filter_var($href, FILTER_VALIDATE_URL)) {
            return $this->normalizeUrl($href);
        }

        $parts = parse_url($base);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        $origin = $parts['scheme'].'://'.$parts['host'].
            (isset($parts['port']) ? ':'.$parts['port'] : '');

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
        $url = trim($url);
        $parts = parse_url($url);

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            throw new RuntimeException('Website URL is invalid.');
        }

        $scheme = strtolower((string) $parts['scheme']);
        $host = strtolower((string) $parts['host']);
        $port = isset($parts['port']) ? (int) $parts['port'] : null;

        if (! in_array($scheme, ['http', 'https'], true)) {
            throw new RuntimeException('Only HTTP and HTTPS websites can be imported.');
        }

        if ($port !== null && ! in_array($port, [80, 443], true)) {
            throw new RuntimeException('Custom website ports are not allowed.');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new RuntimeException('Website URLs with credentials are not allowed.');
        }

        $path = preg_replace('#/+#', '/', (string) ($parts['path'] ?? '/')) ?: '/';
        $query = '';

        return $scheme.'://'.$host.($port ? ':'.$port : '').$path.$query;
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
            if (! filter_var(
                $ip,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
            )) {
                throw new RuntimeException('Website resolves to a private or reserved network.');
            }
        }
    }

    private function cleanText(string $value): string
    {
        $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;

        return trim($value);
    }

    private function kind(string $url, string $title): string
    {
        $value = strtolower($url.' '.$title);

        return match (true) {
            str_contains($value, 'faq') => 'faq',
            str_contains($value, 'privacy'),
            str_contains($value, 'terms'),
            str_contains($value, 'policy') => 'policy',
            str_contains($value, 'offer'),
            str_contains($value, 'deal'),
            str_contains($value, 'discount') => 'offer',
            str_contains($value, 'product') => 'product',
            str_contains($value, 'tour'),
            str_contains($value, 'service') => 'service',
            default => 'fact',
        };
    }
}
