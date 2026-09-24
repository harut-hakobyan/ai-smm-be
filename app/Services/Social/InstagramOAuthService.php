<?php
declare(strict_types=1);

namespace App\Services\Social;

use Illuminate\Http\Client\PendingRequest;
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
     * @return array{account_id:string,username:?string,access_token:string,expires_in:int,scopes:array<int,string>}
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
            'access_token' => $longToken,
            'expires_in' => max(1, (int) $longResponse->json('expires_in', 5184000)),
            'scopes' => config('social.instagram.scopes', []),
        ];
    }

    private function http(): PendingRequest
    {
        return Http::acceptJson()
            ->timeout(30)
            ->retry(2, 500, throw: false);
    }
}
