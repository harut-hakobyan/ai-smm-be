<?php
declare(strict_types=1);

namespace App\Services\OpenAI;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

final class OpenAiStructuredResponsesClient
{
    /**
     * @param array<string,mixed> $schema
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function generate(
        string $name,
        array $schema,
        string $instructions,
        array $input,
        string $model,
        string $reasoningEffort = 'low',
        int $maxOutputTokens = 4000,
        int $timeoutSeconds = 90,
    ): array {
        $response = $this->client($timeoutSeconds)->post('/responses', [
            'model' => $model,
            'store' => false,
            'reasoning' => ['effort' => $reasoningEffort],
            'max_output_tokens' => $maxOutputTokens,
            'instructions' => $instructions,
            'input' => json_encode(
                $input,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            ),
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
                'OpenAI structured response failed',
                $response,
            ));
        }

        foreach ($response->json('output', []) as $output) {
            if (! is_array($output)) {
                continue;
            }

            foreach ($output['content'] ?? [] as $part) {
                if (($part['type'] ?? null) !== 'output_text' || ! is_string($part['text'] ?? null)) {
                    continue;
                }

                try {
                    $decoded = json_decode($part['text'], true, 512, JSON_THROW_ON_ERROR);
                } catch (Throwable $exception) {
                    throw new RuntimeException(
                        'OpenAI returned invalid structured JSON.',
                        previous: $exception,
                    );
                }

                if (is_array($decoded)) {
                    return $decoded;
                }
            }
        }

        throw new RuntimeException('OpenAI returned no structured output text.');
    }

    private function client(int $timeoutSeconds): PendingRequest
    {
        $key = config('social.openai.api_key');

        if (! is_string($key) || trim($key) === '') {
            throw new RuntimeException('OpenAI API key is not configured.');
        }

        return Http::withToken($key)
            ->acceptJson()
            ->connectTimeout(10)
            ->timeout(max(30, min(540, $timeoutSeconds)))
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
