<?php
declare(strict_types=1);

namespace App\Services\OpenAI;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class OpenAiAgentsClient
{
    /** @param array<string,mixed> $agent */
    public function createSession(array $agent, string $input, int $tenantId): array
    {
        $response = $this->client()->post('/agents/sessions', [
            'agent' => $agent,
            'environment' => ['type' => 'none'],
            'input' => $input,
            'metadata' => [
                'application' => 'ai-smm',
                'purpose' => 'smm-director-shadow',
                'tenant_id' => (string) $tenantId,
            ],
        ]);

        return $this->json($response, 'Could not create the OpenAI SMM Director session.');
    }

    public function retrieveSession(string $sessionId): array
    {
        return $this->json(
            $this->client()->get('/agents/sessions/'.rawurlencode($sessionId)),
            'Could not retrieve the OpenAI SMM Director session.',
        );
    }

    /** @return list<array<string,mixed>> */
    public function listItems(string $sessionId): array
    {
        $json = $this->json(
            $this->client()->get(
                '/agents/sessions/'.rawurlencode($sessionId).'/items',
                ['order' => 'desc', 'limit' => 100],
            ),
            'Could not retrieve OpenAI SMM Director output.',
        );

        $data = $json['data'] ?? [];

        return is_array($data) ? array_values(array_filter($data, 'is_array')) : [];
    }

    private function client(): PendingRequest
    {
        $key = config('social.openai.api_key');

        if (! is_string($key) || trim($key) === '') {
            throw new RuntimeException('OpenAI API key is not configured for the SMM Director.');
        }

        return Http::withToken($key)
            ->withHeaders([
                'OpenAI-Beta' => 'agents=v1',
                'Content-Type' => 'application/json',
            ])
            ->acceptJson()
            ->connectTimeout(10)
            ->timeout(max(15, (int) config('social.openai.director.timeout_seconds', 180)))
            ->baseUrl('https://api.openai.com/v1');
    }

    private function json(Response $response, string $prefix): array
    {
        if (! $response->successful()) {
            throw new RuntimeException($this->failure($prefix, $response));
        }

        $json = $response->json();

        if (! is_array($json)) {
            throw new RuntimeException($prefix.' OpenAI returned invalid JSON.');
        }

        return $json;
    }

    private function failure(string $prefix, Response $response): string
    {
        $message = $response->json('error.message');
        $code = $response->json('error.code');
        $type = $response->json('error.type');

        $details = array_values(array_filter([
            is_string($code) && $code !== '' ? $code : null,
            is_string($type) && $type !== '' ? $type : null,
            is_string($message) && $message !== '' ? mb_substr($message, 0, 500) : null,
        ]));

        return $prefix.' (HTTP '.$response->status()
            .($details !== [] ? ' / '.implode(' / ', $details) : '')
            .').';
    }
}
