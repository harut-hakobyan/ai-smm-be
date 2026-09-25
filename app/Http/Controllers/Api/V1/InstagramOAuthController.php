<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\SocialConnection;
use App\Models\SocialOAuthState;
use App\Models\Tenant;
use App\Services\Social\InstagramOAuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Throwable;

final class InstagramOAuthController extends Controller
{
    public function __construct(private readonly InstagramOAuthService $instagram) {}

    public function connect(Request $request, Tenant $tenant): JsonResponse
    {
        $this->ensureCanManageConnections($request, $tenant);

        $validated = $request->validate([
            'return_to' => ['nullable', 'in:/dashboard,/onboarding'],
        ]);

        if (! $this->instagram->isConfigured()) {
            return response()->json([
                'message' => 'Instagram OAuth is not configured on this server yet.',
            ], 422);
        }

        $plainState = Str::random(80);
        $expiresAt = now()->addMinutes(10);

        SocialOAuthState::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $request->user()->id,
            'provider' => 'instagram',
            'return_to' => $validated['return_to'] ?? '/dashboard',
            'state_hash' => hash('sha256', $plainState),
            'expires_at' => $expiresAt,
        ]);

        return response()->json([
            'data' => [
                'authorization_url' => $this->instagram->authorizationUrl($plainState),
                'expires_at' => $expiresAt->toIso8601String(),
                'scopes' => config('social.instagram.scopes', []),
            ],
        ]);
    }

    public function callback(Request $request): RedirectResponse
    {
        $frontend = rtrim((string) config('app.frontend_url'), '/');

        if ($request->filled('error')) {
            return redirect()->away($frontend.'/dashboard?instagram=cancelled');
        }

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:4096'],
            'state' => ['required', 'string', 'max:255'],
        ]);

        $stateHash = hash('sha256', $validated['state']);

        $oauthState = SocialOAuthState::query()
            ->where('provider', 'instagram')
            ->where('state_hash', $stateHash)
            ->whereNull('consumed_at')
            ->where('expires_at', '>', now())
            ->first();

        if ($oauthState === null) {
            return redirect()->away($frontend.'/dashboard?instagram=invalid_state');
        }

        $consumed = SocialOAuthState::query()
            ->whereKey($oauthState->id)
            ->whereNull('consumed_at')
            ->update(['consumed_at' => now()]);

        if ($consumed !== 1) {
            return redirect()->away($frontend.'/dashboard?instagram=invalid_state');
        }

        try {
            $account = $this->instagram->exchangeAuthorizationCode($validated['code']);
            $subscribedFields = $this->instagram->subscribeWebhooks(
                $account['account_id'],
                $account['access_token'],
            );

            $capabilities = $this->instagram->verifyCapabilities(
                $account['account_id'],
                $account['access_token'],
                $subscribedFields,
            );

            SocialConnection::query()->updateOrCreate(
                [
                    'tenant_id' => $oauthState->tenant_id,
                    'platform' => 'instagram',
                    'account_id' => $account['account_id'],
                ],
                [
                    'username' => $account['username'],
                    'access_token' => $account['access_token'],
                    'refresh_token' => null,
                    'scopes' => $capabilities['verified_scopes'],
                    'profile_data' => [
                        'account_type' => $account['account_type'] ?? null,
                        'requested_scopes' => $account['requested_scopes'] ?? [],
                        'verified_capabilities' => $capabilities['capabilities'],
                        'capability_diagnostics' => $capabilities['diagnostics'],
                    ],
                    'status' => 'active',
                    'connected_at' => now(),
                    'token_expires_at' => now()->addSeconds($account['expires_in']),
                    'webhook_subscribed_fields' => $subscribedFields,
                    'webhook_subscription_checked_at' => now(),
                ],
            );

            $tenant = Tenant::query()->findOrFail($oauthState->tenant_id);

            $returnTo = in_array($oauthState->return_to, ['/dashboard', '/onboarding'], true)
                ? $oauthState->return_to
                : '/dashboard';

            return redirect()->away(
                $frontend.$returnTo.'?instagram=connected&workspace='.rawurlencode($tenant->slug),
            );
        } catch (Throwable $exception) {
            report($exception);

            return redirect()->away($frontend.'/dashboard?instagram=error');
        }
    }

    private function ensureCanManageConnections(Request $request, Tenant $tenant): void
    {
        $membership = $request->user()
            ->tenants()
            ->whereKey($tenant->id)
            ->first();

        $role = $membership?->pivot?->role;

        abort_unless(in_array($role, ['owner', 'admin'], true), 403);
    }
}
