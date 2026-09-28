<?php
declare(strict_types=1);

namespace App\Services\Social;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

final class MetaAdsOAuthService
{
    public function isConfigured(): bool
    {
        return config('social.meta_ads.enabled') === true
            && filled(config('social.meta_ads.client_id'))
            && filled(config('social.meta_ads.client_secret'))
            && filled(config('social.meta_ads.redirect_uri'));
    }

    public function authorizationUrl(string $state): string
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('Meta Ads OAuth is not configured.');
        }

        $query = http_build_query([
            'client_id' => config('social.meta_ads.client_id'),
            'redirect_uri' => config('social.meta_ads.redirect_uri'),
            'state' => $state,
            'response_type' => 'code',
            'scope' => implode(',', config('social.meta_ads.scopes', [])),
        ], '', '&', PHP_QUERY_RFC3986);

        return 'https://www.facebook.com/'
            .trim((string) config('social.meta_ads.graph_version', 'v24.0'), '/')
            .'/dialog/oauth?'.$query;
    }

    /**
     * @return array{
     *   access_token:string,
     *   token_type:string,
     *   expires_in:int,
     *   requested_scopes:list<string>,
     *   verification:array<string,mixed>
     * }
     */
    public function exchangeAuthorizationCode(string $code): array
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('Meta Ads OAuth is not configured.');
        }

        $short = $this->http()->get($this->graphUrl('oauth/access_token'), [
            'client_id' => config('social.meta_ads.client_id'),
            'client_secret' => config('social.meta_ads.client_secret'),
            'redirect_uri' => config('social.meta_ads.redirect_uri'),
            'code' => $code,
        ]);

        if (! $short->successful()) {
            throw new RuntimeException(
                'Meta rejected the authorization-code exchange'
                .$this->failure($short).'.',
            );
        }

        $shortToken = trim((string) $short->json('access_token'));

        if ($shortToken === '') {
            throw new RuntimeException(
                'Meta did not return an access token after authorization.',
            );
        }

        $long = $this->http()->get($this->graphUrl('oauth/access_token'), [
            'grant_type' => 'fb_exchange_token',
            'client_id' => config('social.meta_ads.client_id'),
            'client_secret' => config('social.meta_ads.client_secret'),
            'fb_exchange_token' => $shortToken,
        ]);

        $token = $long->successful()
            && is_string($long->json('access_token'))
            && trim((string) $long->json('access_token')) !== ''
                ? trim((string) $long->json('access_token'))
                : $shortToken;

        $expiresIn = $long->successful()
            ? max(1, (int) $long->json('expires_in', 3600))
            : max(1, (int) $short->json('expires_in', 3600));

        return [
            'access_token' => $token,
            'token_type' => (string) (
                $long->json('token_type')
                ?? $short->json('token_type')
                ?? 'bearer'
            ),
            'expires_in' => $expiresIn,
            'requested_scopes' => array_values(
                config('social.meta_ads.scopes', []),
            ),
            'verification' => $this->verify($token),
        ];
    }

    /** @return array<string,mixed> */
    public function verify(string $accessToken): array
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('Meta Ads OAuth is not configured.');
        }

        $debug = $this->http()->get($this->graphUrl('debug_token'), [
            'input_token' => $accessToken,
            'access_token' => (string) config('social.meta_ads.client_id')
                .'|'.(string) config('social.meta_ads.client_secret'),
        ]);

        if (! $debug->successful()) {
            throw new RuntimeException(
                'Meta token validation failed'.$this->failure($debug).'.',
            );
        }

        $debugData = is_array($debug->json('data'))
            ? $debug->json('data')
            : [];

        if (($debugData['is_valid'] ?? false) !== true) {
            throw new RuntimeException('Meta reports that the access token is invalid.');
        }

        $profile = $this->http()
            ->withToken($accessToken)
            ->get($this->graphUrl('me'), [
                'fields' => 'id,name',
            ]);

        if (! $profile->successful()) {
            throw new RuntimeException(
                'Meta profile lookup failed'.$this->failure($profile).'.',
            );
        }

        $permissionsResponse = $this->http()
            ->withToken($accessToken)
            ->get($this->graphUrl('me/permissions'));

        if (! $permissionsResponse->successful()) {
            throw new RuntimeException(
                'Meta permissions lookup failed'
                .$this->failure($permissionsResponse).'.',
            );
        }

        $permissions = collect($permissionsResponse->json('data', []))
            ->filter(static fn ($row): bool => is_array($row))
            ->mapWithKeys(static fn (array $row): array => [
                (string) ($row['permission'] ?? '') => (string) ($row['status'] ?? ''),
            ])
            ->filter(static fn (string $status, string $permission): bool =>
                $permission !== ''
            )
            ->all();

        $accountsResponse = $this->http()
            ->withToken($accessToken)
            ->get($this->graphUrl('me/adaccounts'), [
                'fields' => implode(',', [
                    'id',
                    'account_id',
                    'name',
                    'account_status',
                    'currency',
                    'timezone_name',
                    'timezone_offset_hours_utc',
                    'disable_reason',
                ]),
                'limit' => 100,
            ]);

        if (! $accountsResponse->successful()) {
            throw new RuntimeException(
                'Meta ad-account discovery failed'
                .$this->failure($accountsResponse).'.',
            );
        }

        $accounts = collect($accountsResponse->json('data', []))
            ->filter(static fn ($row): bool => is_array($row))
            ->map(static fn (array $row): array => [
                'id' => trim((string) ($row['id'] ?? '')),
                'account_id' => trim((string) ($row['account_id'] ?? '')),
                'name' => trim((string) ($row['name'] ?? '')) ?: null,
                'account_status' => is_numeric($row['account_status'] ?? null)
                    ? (int) $row['account_status']
                    : null,
                'currency' => trim((string) ($row['currency'] ?? '')) ?: null,
                'timezone_name' => trim((string) ($row['timezone_name'] ?? '')) ?: null,
                'timezone_offset_hours_utc' => is_numeric(
                    $row['timezone_offset_hours_utc'] ?? null,
                )
                    ? (float) $row['timezone_offset_hours_utc']
                    : null,
                'disable_reason' => is_numeric($row['disable_reason'] ?? null)
                    ? (int) $row['disable_reason']
                    : null,
            ])
            ->filter(static fn (array $row): bool => $row['id'] !== '')
            ->values()
            ->all();

        $granted = collect($permissions)
            ->filter(static fn (string $status): bool => $status === 'granted')
            ->keys()
            ->values()
            ->all();

        $required = ['ads_management', 'ads_read'];
        $missingRequired = array_values(array_diff($required, $granted));

        return [
            'meta_user_id' => trim((string) $profile->json('id')),
            'meta_user_name' => trim((string) $profile->json('name')) ?: null,
            'permissions' => $permissions,
            'granted_permissions' => $granted,
            'available_ad_accounts' => $accounts,
            'token' => [
                'is_valid' => true,
                'app_id' => isset($debugData['app_id'])
                    ? (string) $debugData['app_id']
                    : null,
                'user_id' => isset($debugData['user_id'])
                    ? (string) $debugData['user_id']
                    : null,
                'expires_at' => is_numeric($debugData['expires_at'] ?? null)
                    ? (int) $debugData['expires_at']
                    : null,
                'data_access_expires_at' => is_numeric(
                    $debugData['data_access_expires_at'] ?? null,
                )
                    ? (int) $debugData['data_access_expires_at']
                    : null,
            ],
            'capabilities' => [
                'token_valid' => true,
                'ads_management' => in_array('ads_management', $granted, true),
                'ads_read' => in_array('ads_read', $granted, true),
                'business_management' => in_array('business_management', $granted, true),
                'ad_accounts_visible' => count($accounts) > 0,
                'required_permissions_ready' => $missingRequired === [],
                'planning_only' => true,
                'execution_allowed' => false,
            ],
            'diagnostics' => [
                'missing_required_permissions' => $missingRequired,
                'requested_scopes' => array_values(
                    config('social.meta_ads.scopes', []),
                ),
                'ad_accounts_count' => count($accounts),
                'graph_version' => (string) config(
                    'social.meta_ads.graph_version',
                    'v24.0',
                ),
                'verified_at' => now()->toIso8601String(),
            ],
        ];
    }

    /** @return array<string,mixed> */
    public function verifyAdAccount(
        string $accessToken,
        string $adAccountId,
    ): array {
        $normalized = $this->normalizeAdAccountId($adAccountId);

        $response = $this->http()
            ->withToken($accessToken)
            ->get($this->graphUrl($normalized), [
                'fields' => implode(',', [
                    'id',
                    'account_id',
                    'name',
                    'account_status',
                    'currency',
                    'timezone_name',
                    'timezone_offset_hours_utc',
                    'disable_reason',
                ]),
            ]);

        if (! $response->successful()) {
            throw new RuntimeException(
                'Meta ad-account verification failed'
                .$this->failure($response).'.',
            );
        }

        return [
            'id' => trim((string) $response->json('id')),
            'account_id' => trim((string) $response->json('account_id')),
            'name' => trim((string) $response->json('name')) ?: null,
            'account_status' => is_numeric($response->json('account_status'))
                ? (int) $response->json('account_status')
                : null,
            'currency' => trim((string) $response->json('currency')) ?: null,
            'timezone_name' => trim((string) $response->json('timezone_name')) ?: null,
            'timezone_offset_hours_utc' => is_numeric(
                $response->json('timezone_offset_hours_utc'),
            )
                ? (float) $response->json('timezone_offset_hours_utc')
                : null,
            'disable_reason' => is_numeric($response->json('disable_reason'))
                ? (int) $response->json('disable_reason')
                : null,
        ];
    }

    public function normalizeAdAccountId(string $value): string
    {
        $value = trim($value);

        if ($value === '') {
            throw new RuntimeException('Meta ad account id is required.');
        }

        $raw = Str::startsWith($value, 'act_')
            ? Str::after($value, 'act_')
            : $value;

        if (! ctype_digit($raw)) {
            throw new RuntimeException('Meta ad account id is invalid.');
        }

        return 'act_'.$raw;
    }

    private function graphUrl(string $path): string
    {
        $base = rtrim(
            (string) config(
                'social.meta_ads.graph_base_url',
                'https://graph.facebook.com',
            ),
            '/',
        );
        $version = trim(
            (string) config('social.meta_ads.graph_version', 'v24.0'),
            '/',
        );

        return $base.'/'.$version.'/'.ltrim($path, '/');
    }

    private function failure(Response $response): string
    {
        $parts = array_values(array_filter([
            $response->json('error.code'),
            $response->json('error.error_subcode'),
            is_string($response->json('error.message'))
                ? mb_substr((string) $response->json('error.message'), 0, 400)
                : null,
        ], static fn ($value): bool =>
            is_string($value) || is_int($value)
        ));

        return ' (HTTP '.$response->status()
            .($parts !== [] ? ' / '.implode(' / ', array_map('strval', $parts)) : '')
            .')';
    }

    private function http(): PendingRequest
    {
        return Http::acceptJson()
            ->connectTimeout(10)
            ->timeout(60)
            ->retry(2, 500, throw: false);
    }
}
