<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialConnection;
use RuntimeException;

final class RefreshInstagramConnectionCapabilities
{
    public function __construct(
        private readonly InstagramOAuthService $instagram,
    ) {}

    /** @return array<string,mixed> */
    public function refresh(SocialConnection $connection): array
    {
        if ($connection->platform !== 'instagram'
            || $connection->status !== 'active') {
            throw new RuntimeException(
                'Only active Instagram connections can refresh capabilities.',
            );
        }

        $token = (string) $connection->access_token;

        if ($token === '') {
            throw new RuntimeException(
                'Instagram connection has no access token.',
            );
        }

        if ($connection->token_expires_at
            && $connection->token_expires_at->isPast()) {
            throw new RuntimeException(
                'Instagram access token has expired.',
            );
        }

        $subscribedFields = $this->instagram->currentWebhookSubscriptions(
            (string) $connection->account_id,
            $token,
        );

        $verified = $this->instagram->verifyCapabilities(
            (string) $connection->account_id,
            $token,
            $subscribedFields,
        );

        $profileData = is_array($connection->profile_data)
            ? $connection->profile_data
            : [];

        $connection->forceFill([
            'scopes' => $verified['verified_scopes'],
            'profile_data' => [
                ...$profileData,
                'requested_scopes' => array_values(
                    config('social.instagram.scopes', []),
                ),
                'verified_capabilities' => $verified['capabilities'],
                'capability_diagnostics' => $verified['diagnostics'],
            ],
            'webhook_subscribed_fields' => $subscribedFields,
            'webhook_subscription_checked_at' => now(),
        ])->save();

        return [
            'connection_id' => $connection->id,
            'tenant_id' => $connection->tenant_id,
            'username' => $connection->username,
            'verified_scopes' => $verified['verified_scopes'],
            'capabilities' => $verified['capabilities'],
            'webhook_subscribed_fields' => $subscribedFields,
        ];
    }
}
