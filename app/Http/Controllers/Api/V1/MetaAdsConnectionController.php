<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\MetaAdsConnection;
use App\Models\SocialOAuthState;
use App\Models\Tenant;
use App\Services\Social\MetaAdsOAuthService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Throwable;

final class MetaAdsConnectionController extends Controller
{
    public function __construct(
        private readonly MetaAdsOAuthService $metaAds,
    ) {}

    public function show(Tenant $tenant): JsonResponse
    {
        $connection = MetaAdsConnection::query()
            ->where('tenant_id', $tenant->id)
            ->first();

        return response()->json([
            'data' => $this->publicState($connection),
        ]);
    }

    public function connect(Request $request, Tenant $tenant): JsonResponse
    {
        $this->ensureCanManage($request, $tenant);

        $validated = $request->validate([
            'return_to' => [
                'sometimes',
                'string',
                'in:/dashboard,/dashboard/paid-growth,/dashboard/connections',
            ],
        ]);

        if (! $this->metaAds->isConfigured()) {
            return response()->json([
                'message' => 'Meta Ads OAuth is not configured on this server yet.',
            ], 422);
        }

        $plainState = Str::random(80);
        $expiresAt = now()->addMinutes(10);

        SocialOAuthState::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $request->user()->id,
            'provider' => 'meta_ads',
            'return_to' => $validated['return_to'] ?? '/dashboard/paid-growth',
            'state_hash' => hash('sha256', $plainState),
            'expires_at' => $expiresAt,
        ]);

        return response()->json([
            'data' => [
                'authorization_url' => $this->metaAds->authorizationUrl($plainState),
                'expires_at' => $expiresAt->toIso8601String(),
                'scopes' => array_values(config('social.meta_ads.scopes', [])),
            ],
        ]);
    }

    public function callback(Request $request): RedirectResponse
    {
        $frontend = rtrim((string) config('app.frontend_url'), '/');

        if ($request->filled('error')) {
            return redirect()->away(
                $frontend.'/dashboard/paid-growth?meta_ads=cancelled',
            );
        }

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:4096'],
            'state' => ['required', 'string', 'max:255'],
        ]);

        $stateHash = hash('sha256', $validated['state']);

        $oauthState = SocialOAuthState::query()
            ->where('provider', 'meta_ads')
            ->where('state_hash', $stateHash)
            ->whereNull('consumed_at')
            ->where('expires_at', '>', now())
            ->first();

        if (! $oauthState) {
            return redirect()->away(
                $frontend.'/dashboard/paid-growth?meta_ads=invalid_state',
            );
        }

        $consumed = SocialOAuthState::query()
            ->whereKey($oauthState->id)
            ->whereNull('consumed_at')
            ->update(['consumed_at' => now()]);

        if ($consumed !== 1) {
            return redirect()->away(
                $frontend.'/dashboard/paid-growth?meta_ads=invalid_state',
            );
        }

        try {
            $account = $this->metaAds->exchangeAuthorizationCode(
                $validated['code'],
            );

            $verification = $account['verification'];
            $accounts = is_array($verification['available_ad_accounts'] ?? null)
                ? $verification['available_ad_accounts']
                : [];

            $selected = count($accounts) === 1 ? $accounts[0] : null;

            $capabilities = is_array($verification['capabilities'] ?? null)
                ? $verification['capabilities']
                : [];

            $capabilities['account_selected'] = is_array($selected);
            $capabilities['planning_only'] = true;
            $capabilities['execution_allowed'] = false;

            $status = $this->statusFor(
                $capabilities,
                $accounts,
                $selected,
            );

            $debugExpiresAt = $verification['token']['expires_at'] ?? null;
            $expiresAt = is_numeric($debugExpiresAt)
                && (int) $debugExpiresAt > time()
                    ? CarbonImmutable::createFromTimestampUTC(
                        (int) $debugExpiresAt,
                    )
                    : now()->addSeconds((int) $account['expires_in']);

            MetaAdsConnection::query()->updateOrCreate(
                ['tenant_id' => $oauthState->tenant_id],
                [
                    'status' => $status,
                    'meta_user_id' => $verification['meta_user_id'] ?? null,
                    'meta_user_name' => $verification['meta_user_name'] ?? null,
                    'access_token' => $account['access_token'],
                    'token_type' => $account['token_type'],
                    'token_expires_at' => $expiresAt,
                    'requested_scopes' => $account['requested_scopes'],
                    'permissions' => $verification['permissions'] ?? [],
                    'available_ad_accounts' => $accounts,
                    'selected_ad_account_id' => $selected['id'] ?? null,
                    'selected_ad_account_name' => $selected['name'] ?? null,
                    'selected_ad_account_currency' => $selected['currency'] ?? null,
                    'selected_ad_account_timezone' => $selected['timezone_name'] ?? null,
                    'selected_ad_account_status' => $selected['account_status'] ?? null,
                    'capabilities' => $capabilities,
                    'diagnostics' => $verification['diagnostics'] ?? [],
                    'last_error' => null,
                    'connected_at' => now(),
                    'last_verified_at' => now(),
                ],
            );

            $tenant = Tenant::query()->findOrFail($oauthState->tenant_id);
            $returnTo = in_array(
                $oauthState->return_to,
                ['/dashboard', '/dashboard/paid-growth', '/dashboard/connections'],
                true,
            )
                ? $oauthState->return_to
                : '/dashboard/paid-growth';

            return redirect()->away(
                $frontend.$returnTo
                .'?meta_ads=connected&workspace='
                .rawurlencode($tenant->slug),
            );
        } catch (Throwable $exception) {
            report($exception);

            MetaAdsConnection::query()->updateOrCreate(
                ['tenant_id' => $oauthState->tenant_id],
                [
                    'status' => 'error',
                    'last_error' => Str::limit(
                        $exception->getMessage(),
                        4000,
                        '',
                    ),
                    'last_verified_at' => now(),
                ],
            );

            return redirect()->away(
                $frontend.'/dashboard/paid-growth?meta_ads=error',
            );
        }
    }

    public function selectAccount(
        Request $request,
        Tenant $tenant,
    ): JsonResponse {
        $this->ensureCanManage($request, $tenant);

        $validated = $request->validate([
            'ad_account_id' => ['required', 'string', 'max:64'],
        ]);

        $connection = MetaAdsConnection::query()
            ->where('tenant_id', $tenant->id)
            ->firstOrFail();

        abort_unless(
            is_string($connection->access_token)
                && trim($connection->access_token) !== '',
            422,
            'Meta Ads connection has no usable access token.',
        );

        try {
            $selected = $this->metaAds->verifyAdAccount(
                $connection->access_token,
                $validated['ad_account_id'],
            );

            $known = collect($connection->available_ad_accounts ?? [])
                ->contains(function ($row) use ($selected): bool {
                    if (! is_array($row)) {
                        return false;
                    }

                    return (string) ($row['id'] ?? '') === (string) $selected['id']
                        || (
                            isset($row['account_id'], $selected['account_id'])
                            && (string) $row['account_id']
                                === (string) $selected['account_id']
                        );
                });

            abort_unless(
                $known,
                422,
                'The selected ad account was not present in the verified accessible-account list. Re-verify the connection first.',
            );

            $capabilities = is_array($connection->capabilities)
                ? $connection->capabilities
                : [];

            $capabilities['account_selected'] = true;
            $capabilities['planning_only'] = true;
            $capabilities['execution_allowed'] = false;

            $adAccountChanged = (string) $connection->selected_ad_account_id
                !== (string) $selected['id'];

            $connection->forceFill([
                'status' => ($capabilities['required_permissions_ready'] ?? false)
                    ? 'active'
                    : 'permission_incomplete',
                'selected_ad_account_id' => $selected['id'],
                'selected_ad_account_name' => $selected['name'],
                'selected_ad_account_currency' => $selected['currency'],
                'selected_ad_account_timezone' => $selected['timezone_name'],
                'selected_ad_account_status' => $selected['account_status'],
                ...($adAccountChanged ? $this->emptyExecutionAssets() : []),
                'capabilities' => $capabilities,
                'last_error' => null,
                'last_verified_at' => now(),
            ])->save();

            return response()->json([
                'data' => $this->publicState($connection->refresh()),
            ]);
        } catch (Throwable $exception) {
            report($exception);

            $connection->forceFill([
                'last_error' => Str::limit(
                    $exception->getMessage(),
                    4000,
                    '',
                ),
                'last_verified_at' => now(),
            ])->save();

            throw $exception;
        }
    }

    public function verify(
        Request $request,
        Tenant $tenant,
    ): JsonResponse {
        $this->ensureCanManage($request, $tenant);

        $connection = MetaAdsConnection::query()
            ->where('tenant_id', $tenant->id)
            ->firstOrFail();

        abort_unless(
            is_string($connection->access_token)
                && trim($connection->access_token) !== '',
            422,
            'Meta Ads connection has no usable access token.',
        );

        try {
            $verification = $this->metaAds->verify(
                $connection->access_token,
            );

            $accounts = is_array($verification['available_ad_accounts'] ?? null)
                ? $verification['available_ad_accounts']
                : [];

            $selected = null;

            if (filled($connection->selected_ad_account_id)) {
                $selected = collect($accounts)->first(
                    fn ($row): bool =>
                        is_array($row)
                        && (string) ($row['id'] ?? '')
                            === (string) $connection->selected_ad_account_id,
                );
            }

            if (! $selected && count($accounts) === 1) {
                $selected = $accounts[0];
            }

            $capabilities = is_array($verification['capabilities'] ?? null)
                ? $verification['capabilities']
                : [];
            $capabilities['account_selected'] = is_array($selected);
            $capabilities['planning_only'] = true;
            $capabilities['execution_allowed'] = false;

            $connection->forceFill([
                'status' => $this->statusFor(
                    $capabilities,
                    $accounts,
                    $selected,
                ),
                'meta_user_id' => $verification['meta_user_id'] ?? null,
                'meta_user_name' => $verification['meta_user_name'] ?? null,
                'permissions' => $verification['permissions'] ?? [],
                'available_ad_accounts' => $accounts,
                'selected_ad_account_id' => $selected['id'] ?? null,
                'selected_ad_account_name' => $selected['name'] ?? null,
                'selected_ad_account_currency' => $selected['currency'] ?? null,
                'selected_ad_account_timezone' => $selected['timezone_name'] ?? null,
                'selected_ad_account_status' => $selected['account_status'] ?? null,
                'capabilities' => $capabilities,
                'diagnostics' => $verification['diagnostics'] ?? [],
                'last_error' => null,
                'last_verified_at' => now(),
            ])->save();

            return response()->json([
                'data' => $this->publicState($connection->refresh()),
            ]);
        } catch (Throwable $exception) {
            report($exception);

            $connection->forceFill([
                'status' => 'error',
                'last_error' => Str::limit(
                    $exception->getMessage(),
                    4000,
                    '',
                ),
                'last_verified_at' => now(),
            ])->save();

            return response()->json([
                'data' => $this->publicState($connection->refresh()),
            ], 422);
        }
    }

    public function destroy(
        Request $request,
        Tenant $tenant,
    ): JsonResponse {
        $this->ensureCanManage($request, $tenant);

        MetaAdsConnection::query()
            ->where('tenant_id', $tenant->id)
            ->delete();

        return response()->json([
            'data' => $this->publicState(null),
        ]);
    }

    /** @return array<string,mixed> */
    private function publicState(?MetaAdsConnection $connection): array
    {
        return [
            'configured' => $this->metaAds->isConfigured(),
            'connected' => $connection !== null
                && is_string($connection->access_token)
                && trim($connection->access_token) !== '',
            'status' => $connection?->status ?? 'disconnected',
            'meta_user' => $connection ? [
                'id' => $connection->meta_user_id,
                'name' => $connection->meta_user_name,
            ] : null,
            'requested_scopes' => $connection?->requested_scopes ?? [],
            'permissions' => $connection?->permissions ?? [],
            'available_ad_accounts' => $connection?->available_ad_accounts ?? [],
            'selected_ad_account' => $connection?->selected_ad_account_id ? [
                'id' => $connection->selected_ad_account_id,
                'name' => $connection->selected_ad_account_name,
                'currency' => $connection->selected_ad_account_currency,
                'timezone_name' => $connection->selected_ad_account_timezone,
                'account_status' => $connection->selected_ad_account_status,
            ] : null,
            'execution_assets' => [
                'available_pages' => $connection?->available_pages ?? [],
                'selected_page' => $connection?->selected_page_id ? [
                    'id' => $connection->selected_page_id,
                    'name' => $connection->selected_page_name,
                    'instagram_actor' => $connection->selected_instagram_actor_id ? [
                        'id' => $connection->selected_instagram_actor_id,
                        'username' => $connection->selected_instagram_username,
                    ] : null,
                ] : null,
                'available_pixels' => $connection?->available_pixels ?? [],
                'selected_pixel' => $connection?->selected_pixel_id ? [
                    'id' => $connection->selected_pixel_id,
                    'name' => $connection->selected_pixel_name,
                ] : null,
                'capabilities' => [
                    ...($connection?->asset_capabilities ?? []),
                    'planning_only' => true,
                    'execution_allowed' => false,
                ],
                'last_verified_at' => $connection?->assets_last_verified_at?->toIso8601String(),
            ],
            'capabilities' => [
                ...($connection?->capabilities ?? []),
                'planning_only' => true,
                'execution_allowed' => false,
            ],
            'diagnostics' => $connection?->diagnostics ?? [],
            'token_expires_at' => $connection?->token_expires_at?->toIso8601String(),
            'connected_at' => $connection?->connected_at?->toIso8601String(),
            'last_verified_at' => $connection?->last_verified_at?->toIso8601String(),
            'last_error' => $connection?->last_error,
        ];
    }

    /** @return array<string,mixed> */
    private function emptyExecutionAssets(): array
    {
        return [
            'available_pages' => null,
            'selected_page_id' => null,
            'selected_page_name' => null,
            'selected_instagram_actor_id' => null,
            'selected_instagram_username' => null,
            'available_pixels' => null,
            'selected_pixel_id' => null,
            'selected_pixel_name' => null,
            'asset_capabilities' => null,
            'assets_last_verified_at' => null,
        ];
    }

    private function statusFor(
        array $capabilities,
        array $accounts,
        mixed $selected,
    ): string {
        if (($capabilities['required_permissions_ready'] ?? false) !== true) {
            return 'permission_incomplete';
        }

        if ($accounts === []) {
            return 'no_ad_accounts';
        }

        if (! is_array($selected)) {
            return 'account_selection_required';
        }

        return 'active';
    }

    private function ensureCanManage(
        Request $request,
        Tenant $tenant,
    ): void {
        $membership = $request->user()
            ->tenants()
            ->whereKey($tenant->id)
            ->first();

        abort_unless(
            in_array($membership?->pivot?->role, ['owner', 'admin'], true),
            403,
        );
    }
}
