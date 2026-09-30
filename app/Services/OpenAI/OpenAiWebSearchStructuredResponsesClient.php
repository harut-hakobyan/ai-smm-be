<?php
declare(strict_types=1);

namespace App\Services\OpenAI;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

final class OpenAiWebSearchStructuredResponsesClient
{
    /**
     * @param array<string,mixed> $schema
     * @param array<string,mixed> $input
     * @param array{country?:string,region?:string,city?:string} $location
     * @return array{data:array<string,mixed>,sources:list<array<string,mixed>>,queries:list<string>}
     */
    public function generate(
        string $name,
        array $schema,
        string $instructions,
        array $input,
        string $model,
        array $location = [],
        string $reasoningEffort = 'medium',
        int $maxOutputTokens = 6000,
    ): array {
        $webSearch = [
            'type' => 'web_search',
            'search_context_size' => 'medium',
        ];

        $userLocation = $this->userLocation($location);
        if ($userLocation !== null) {
            $webSearch['user_location'] = $userLocation;
        }

        $response = $this->client()->post('/responses', [
            'model' => $model,
            'store' => false,
            'reasoning' => ['effort' => $reasoningEffort],
            'max_output_tokens' => $maxOutputTokens,
            'instructions' => $instructions,
            'input' => json_encode(
                $input,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            ),
            'tools' => [$webSearch],
            'tool_choice' => 'required',
            'include' => ['web_search_call.action.sources'],
            'text' => [
                'format' => [
                    'type' => 'json_schema',
                    'name' => $name,
                    'strict' => true,
                    'schema' => $schema,
                ],
            ],
        ]);

        if (! $response->successful() || $response->json('status') !== 'completed') {
            throw new RuntimeException($this->failure(
                'OpenAI web-search structured response failed',
                $response,
            ));
        }

        $decoded = null;
        $sources = [];
        $queries = [];

        foreach ($response->json('output', []) as $output) {
            if (! is_array($output)) {
                continue;
            }

            if (($output['type'] ?? null) === 'web_search_call') {
                $action = is_array($output['action'] ?? null)
                    ? $output['action']
                    : [];

                foreach ((array) ($action['queries'] ?? []) as $query) {
                    if (is_string($query) && trim($query) !== '') {
                        $queries[] = trim($query);
                    }
                }

                if (is_string($action['query'] ?? null)
                    && trim((string) $action['query']) !== '') {
                    $queries[] = trim((string) $action['query']);
                }

                foreach ((array) ($action['sources'] ?? []) as $source) {
                    if (! is_array($source)) {
                        continue;
                    }

                    $normalized = $this->normalizeSource($source);
                    if ($normalized !== null) {
                        $sources[$normalized['url']] = $normalized;
                    }
                }

                continue;
            }

            if (($output['type'] ?? null) !== 'message') {
                continue;
            }

            foreach ((array) ($output['content'] ?? []) as $part) {
                if (! is_array($part)
                    || ($part['type'] ?? null) !== 'output_text'
                    || ! is_string($part['text'] ?? null)) {
                    continue;
                }

                foreach ((array) ($part['annotations'] ?? []) as $annotation) {
                    if (! is_array($annotation)
                        || ($annotation['type'] ?? null) !== 'url_citation') {
                        continue;
                    }

                    $normalized = $this->normalizeSource([
                        'url' => $annotation['url'] ?? null,
                        'title' => $annotation['title'] ?? null,
                    ]);

                    if ($normalized !== null) {
                        $sources[$normalized['url']] = $normalized;
                    }
                }

                try {
                    $candidate = json_decode(
                        $part['text'],
                        true,
                        512,
                        JSON_THROW_ON_ERROR,
                    );
                } catch (Throwable $exception) {
                    throw new RuntimeException(
                        'OpenAI returned invalid structured JSON after web search.',
                        previous: $exception,
                    );
                }

                if (is_array($candidate)) {
                    $decoded = $candidate;
                }
            }
        }

        if (! is_array($decoded)) {
            throw new RuntimeException(
                'OpenAI returned no structured output text after web search.',
            );
        }

        return [
            'data' => $decoded,
            'sources' => array_values($sources),
            'queries' => array_values(array_unique($queries)),
        ];
    }

    /** @param array{country?:string,region?:string,city?:string} $location */
    private function userLocation(array $location): ?array
    {
        $country = strtoupper(trim((string) ($location['country'] ?? '')));
        $region = trim((string) ($location['region'] ?? ''));
        $city = trim((string) ($location['city'] ?? ''));

        if ($country === '' && $region === '' && $city === '') {
            return null;
        }

        return array_filter([
            'type' => 'approximate',
            'country' => $country !== '' ? $country : null,
            'region' => $region !== '' ? $region : null,
            'city' => $city !== '' ? $city : null,
        ], static fn ($value): bool => $value !== null);
    }

    /** @param array<string,mixed> $source @return array<string,mixed>|null */
    private function normalizeSource(array $source): ?array
    {
        $url = trim((string) ($source['url'] ?? ''));

        if ($url === '' || ! filter_var($url, FILTER_VALIDATE_URL)) {
            return null;
        }

        return [
            'url' => $url,
            'title' => trim((string) ($source['title'] ?? '')) ?: null,
            'type' => trim((string) ($source['type'] ?? 'web')) ?: 'web',
        ];
    }

    private function client(): PendingRequest
    {
        $key = config('social.openai.api_key');

        if (! is_string($key) || trim($key) === '') {
            throw new RuntimeException('OpenAI API key is not configured.');
        }

        return Http::withToken($key)
            ->acceptJson()
            ->connectTimeout(10)
            ->timeout(max(120, min(540, (int) config(
                'social.openai.market.timeout_seconds',
                300,
            ))))
            ->baseUrl('https://api.openai.com/v1');
    }

    private function failure(string $prefix, Response $response): string
    {
        $parts = array_values(array_filter([
            $response->json('status'),
            $response->json('incomplete_details.reason'),
            $response->json('error.code'),
            $response->json('error.type'),
            is_string($response->json('error.message'))
                ? mb_substr((string) $response->json('error.message'), 0, 500)
                : null,
        ], static fn ($value): bool => is_string($value) && $value !== ''));

        return $prefix.' (HTTP '.$response->status()
            .($parts !== [] ? ' / '.implode(' / ', array_unique($parts)) : '')
            .').';
    }
}
