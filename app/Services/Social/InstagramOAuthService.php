<?php
declare(strict_types=1);

namespace App\Services\Social;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class InstagramOAuthService
{
    public function isConfigured(): bool
    {
        return filled(config('social.instagram.client_id'))
            && filled(config('social.instagram.client_secret'))
            && filled(config('social.instagram.redirect_uri'));
    }

    public function authorizationUrl(string $state): string
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('Instagram OAuth is not configured.');
        }

        $query = http_build_query([
            'client_id' => config('social.instagram.client_id'),
            'redirect_uri' => config('social.instagram.redirect_uri'),
            'response_type' => 'code',
            'scope' => implode(',', config('social.instagram.scopes', [])),
            'state' => $state,
            'enable_fb_login' => '0',
            'force_authentication' => '1',
        ], '', '&', PHP_QUERY_RFC3986);

        return 'https://www.instagram.com/oauth/authorize?'.$query;
    }

    /**
     * @return array{
     *   account_id:string,
     *   username:?string,
     *   account_type:?string,
     *   access_token:string,
     *   expires_in:int,
     *   requested_scopes:list<string>
     * }
     */
    public function exchangeAuthorizationCode(string $code): array
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('Instagram OAuth is not configured.');
        }

        $shortResponse = $this->http()
            ->asForm()
            ->post('https://api.instagram.com/oauth/access_token', [
                'client_id' => config('social.instagram.client_id'),
                'client_secret' => config('social.instagram.client_secret'),
                'grant_type' => 'authorization_code',
                'redirect_uri' => config('social.instagram.redirect_uri'),
                'code' => $code,
            ]);

        if (! $shortResponse->successful()) {
            throw new RuntimeException('Instagram rejected the authorization-code exchange.');
        }

        $shortToken = (string) $shortResponse->json('access_token');
        if ($shortToken === '') {
            throw new RuntimeException('Instagram did not return a short-lived access token.');
        }

        $longResponse = $this->http()->get('https://graph.instagram.com/access_token', [
            'grant_type' => 'ig_exchange_token',
            'client_secret' => config('social.instagram.client_secret'),
            'access_token' => $shortToken,
        ]);

        if (! $longResponse->successful()) {
            throw new RuntimeException('Instagram rejected the long-lived token exchange.');
        }

        $longToken = (string) $longResponse->json('access_token');
        if ($longToken === '') {
            throw new RuntimeException('Instagram did not return a long-lived access token.');
        }

        $profileResponse = $this->http()->get('https://graph.instagram.com/me', [
            'fields' => 'id,username,account_type',
            'access_token' => $longToken,
        ]);

        if (! $profileResponse->successful()) {
            throw new RuntimeException('Instagram profile lookup failed after authorization.');
        }

        $accountId = (string) $profileResponse->json('id');
        if ($accountId === '') {
            throw new RuntimeException('Instagram did not return an account id.');
        }

        return [
            'account_id' => $accountId,
            'username' => $profileResponse->json('username'),
            'account_type' => is_string($profileResponse->json('account_type'))
                ? $profileResponse->json('account_type')
                : null,
            'access_token' => $longToken,
            'expires_in' => max(1, (int) $longResponse->json('expires_in', 5184000)),
            'requested_scopes' => array_values(config('social.instagram.scopes', [])),
        ];
    }

    /**
     * Verify effective Instagram capabilities using safe authenticated calls.
     *
     * @param list<string> $subscribedFields
     * @return array{
     *   verified_scopes:list<string>,
     *   capabilities:array<string,bool>,
     *   diagnostics:array<string,mixed>
     * }
     */
    public function verifyCapabilities(
        string $accountId,
        string $accessToken,
        array $subscribedFields,
    ): array {
        $verifiedScopes = ['instagram_business_basic'];

        $commentsVerified = in_array('comments', $subscribedFields, true);
        $messagesVerified = in_array('messages', $subscribedFields, true);

        if ($commentsVerified) {
            $verifiedScopes[] = 'instagram_business_manage_comments';
        }

        if ($messagesVerified) {
            $verifiedScopes[] = 'instagram_business_manage_messages';
        }

        $publishResponse = $this->http()
            ->withToken($accessToken)
            ->get(
                $this->graphUrl($accountId.'/content_publishing_limit'),
                ['fields' => 'quota_usage,config'],
            );

        $publishVerified = $publishResponse->successful();

        if ($publishVerified) {
            $verifiedScopes[] = 'instagram_business_content_publish';
        }

        $mediaLookupResponse = $this->http()
            ->withToken($accessToken)
            ->get($this->graphUrl('me/media'), [
                'fields' => 'id',
                'limit' => 1,
            ]);

        $insightsMediaId = $mediaLookupResponse->successful()
            && is_string($mediaLookupResponse->json('data.0.id'))
                ? (string) $mediaLookupResponse->json('data.0.id')
                : null;
        $insightsResponse = $insightsMediaId !== null
            ? $this->http()
                ->withToken($accessToken)
                ->get($this->graphUrl($insightsMediaId.'/insights'), [
                    'metric' => 'reach',
                ])
            : null;
        $insightsVerified = $insightsResponse?->successful() === true;

        if ($insightsVerified) {
            $verifiedScopes[] = 'instagram_business_manage_insights';
        }

        return [
            'verified_scopes' => array_values(array_unique($verifiedScopes)),
            'capabilities' => [
                'basic' => true,
                'manage_comments' => $commentsVerified,
                'manage_messages' => $messagesVerified,
                'content_publish' => $publishVerified,
                'manage_insights' => $insightsVerified,
            ],
            'diagnostics' => [
                'requested_scopes' => array_values(
                    config('social.instagram.scopes', []),
                ),
                'webhook_subscribed_fields' => array_values(
                    array_unique($subscribedFields),
                ),
                'content_publishing_limit' => [
                    'verified' => $publishVerified,
                    'http_status' => $publishResponse->status(),
                    'quota_usage' => $publishResponse->json('data.0.quota_usage'),
                    'quota_total' => $publishResponse->json('data.0.config.quota_total'),
                    'quota_duration' => $publishResponse->json('data.0.config.quota_duration'),
                    'error' => $publishVerified
                        ? null
                        : $this->metaFailure($publishResponse),
                ],
                'media_insights' => [
                    'verified' => $insightsVerified,
                    'probe_media_id' => $insightsMediaId,
                    'media_lookup_http_status' => $mediaLookupResponse->status(),
                    'http_status' => $insightsResponse?->status(),
                    'error' => $insightsVerified
                        ? null
                        : ($insightsResponse !== null
                            ? $this->metaFailure($insightsResponse)
                            : ($mediaLookupResponse->successful()
                                ? 'No recent media is available to verify Instagram insights access.'
                                : $this->metaFailure($mediaLookupResponse))),
                ],
                'verified_at' => now()->toIso8601String(),
            ],
        ];
    }

    /** @return list<string> */
    public function subscribeWebhooks(string $accountId, string $accessToken): array
    {
        $url = $this->graphUrl($accountId.'/subscribed_apps');
        $fields = ['comments', 'messages'];

        $response = $this->http()
            ->withToken($accessToken)
            ->asForm()
            ->post($url, [
                'subscribed_fields' => implode(',', $fields),
            ]);

        if (! $response->successful() || $response->json('success') !== true) {
            throw new RuntimeException(
                'Instagram webhook subscription failed'.$this->metaFailure($response).'.',
            );
        }

        $subscribed = $this->currentWebhookSubscriptions(
            $accountId,
            $accessToken,
        );

        foreach ($fields as $field) {
            if (! in_array($field, $subscribed, true)) {
                throw new RuntimeException(
                    'Instagram webhook subscription verification is missing '.$field.'.',
                );
            }
        }

        return $subscribed;
    }

    /** @return list<string> */
    public function currentWebhookSubscriptions(
        string $accountId,
        string $accessToken,
    ): array {
        $response = $this->http()
            ->withToken($accessToken)
            ->get($this->graphUrl($accountId.'/subscribed_apps'));

        if (! $response->successful()) {
            return [];
        }

        return collect($response->json('data', []))
            ->flatMap(static fn ($row): array =>
                is_array($row) && is_array($row['subscribed_fields'] ?? null)
                    ? $row['subscribed_fields']
                    : []
            )
            ->filter(static fn ($field): bool => is_string($field))
            ->unique()
            ->values()
            ->all();
    }

    private function graphUrl(string $path): string
    {
        $base = rtrim(
            (string) config('social.instagram.graph_base_url', 'https://graph.instagram.com'),
            '/',
        );
        $version = trim((string) config('social.instagram.graph_version', ''));

        return $base.'/'.($version !== '' ? trim($version, '/').'/' : '').ltrim($path, '/');
    }

    private function metaFailure(Response $response): string
    {
        $parts = array_values(array_filter([
            $response->json('error.code'),
            $response->json('error.error_subcode'),
            is_string($response->json('error.message'))
                ? mb_substr((string) $response->json('error.message'), 0, 300)
                : null,
        ], static fn ($value): bool => is_string($value) || is_int($value)));

        return ' (HTTP '.$response->status().
            ($parts !== [] ? ' / '.implode(' / ', array_map('strval', $parts)) : '').')';
    }

    private function http(): PendingRequest
    {
        return Http::acceptJson()
            ->timeout(30)
            ->retry(2, 500, throw: false);
    }
}
