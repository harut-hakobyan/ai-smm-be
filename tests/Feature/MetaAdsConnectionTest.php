<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\MetaAdsConnection;
use App\Models\SocialOAuthState;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class MetaAdsConnectionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('app.frontend_url', 'https://app.example.test');
        config()->set('social.meta_ads.enabled', true);
        config()->set('social.meta_ads.client_id', 'meta-app-id');
        config()->set('social.meta_ads.client_secret', 'meta-app-secret');
        config()->set(
            'social.meta_ads.redirect_uri',
            'https://api.example.test/api/v1/integrations/meta-ads/callback',
        );
        config()->set('social.meta_ads.graph_base_url', 'https://graph.facebook.com');
        config()->set('social.meta_ads.graph_version', 'v24.0');
        config()->set('social.meta_ads.scopes', [
            'ads_management',
            'ads_read',
            'business_management',
            'pages_show_list',
            'pages_read_engagement',
            'instagram_basic',
        ]);
    }

    public function test_meta_ads_oauth_stores_token_encrypted_and_requires_account_selection(): void
    {
        [$user, $tenant] = $this->fixture('Meta Shop', 'meta-shop');

        $connect = $this->actingAs($user)
            ->postJson(
                '/api/v1/tenants/'.$tenant->slug.'/meta-ads/connect',
                ['return_to' => '/dashboard/paid-growth'],
            )
            ->assertOk()
            ->assertJsonPath(
                'data.scopes',
                [
                    'ads_management',
                    'ads_read',
                    'business_management',
                    'pages_show_list',
                    'pages_read_engagement',
                    'instagram_basic',
                ],
            )
            ->json('data.authorization_url');

        $this->assertIsString($connect);
        $this->assertStringContainsString(
            'https://www.facebook.com/v24.0/dialog/oauth?',
            $connect,
        );

        parse_str((string) parse_url($connect, PHP_URL_QUERY), $query);
        $state = (string) ($query['state'] ?? '');

        $this->assertNotSame('', $state);
        $this->assertDatabaseHas('social_oauth_states', [
            'tenant_id' => $tenant->id,
            'provider' => 'meta_ads',
            'state_hash' => hash('sha256', $state),
        ]);

        Http::fake(fn (HttpRequest $request) =>
            $this->metaResponse($request)
        );

        $callback = $this->get(
            '/api/v1/integrations/meta-ads/callback?code=auth-code&state='
            .rawurlencode($state),
        );

        $callback->assertRedirect();
        $this->assertStringContainsString(
            '/dashboard/paid-growth?meta_ads=connected',
            (string) $callback->headers->get('Location'),
        );

        $connection = MetaAdsConnection::query()
            ->where('tenant_id', $tenant->id)
            ->firstOrFail();

        $this->assertSame('account_selection_required', $connection->status);
        $this->assertSame('meta-user-1', $connection->meta_user_id);
        $this->assertSame('long-token', $connection->access_token);
        $this->assertNotSame(
            'long-token',
            (string) $connection->getRawOriginal('access_token'),
        );
        $this->assertNull($connection->selected_ad_account_id);
        $this->assertCount(2, $connection->available_ad_accounts ?? []);
        $this->assertTrue(
            (bool) ($connection->capabilities['required_permissions_ready'] ?? false),
        );
        $this->assertFalse(
            (bool) ($connection->capabilities['execution_allowed'] ?? true),
        );

        $stateRow = SocialOAuthState::query()
            ->where('provider', 'meta_ads')
            ->firstOrFail();
        $this->assertNotNull($stateRow->consumed_at);

        $status = $this->actingAs($user)
            ->getJson('/api/v1/tenants/'.$tenant->slug.'/meta-ads')
            ->assertOk()
            ->assertJsonPath('data.connected', true)
            ->assertJsonPath('data.status', 'account_selection_required')
            ->assertJsonCount(2, 'data.available_ad_accounts')
            ->assertJsonMissing(['access_token' => 'long-token']);

        $this->assertStringNotContainsString(
            'long-token',
            $status->getContent(),
        );

        $this->actingAs($user)
            ->postJson(
                '/api/v1/tenants/'.$tenant->slug.'/meta-ads/select-account',
                ['ad_account_id' => 'act_222'],
            )
            ->assertOk()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.selected_ad_account.id', 'act_222')
            ->assertJsonPath('data.selected_ad_account.currency', 'AMD')
            ->assertJsonPath('data.capabilities.execution_allowed', false);

        $connection->refresh();
        $this->assertSame('active', $connection->status);
        $this->assertSame('act_222', $connection->selected_ad_account_id);
    }

    public function test_meta_ads_discovers_page_instagram_actor_and_pixels_without_execution(): void
    {
        [$user, $tenant] = $this->fixture('Meta Assets', 'meta-assets');

        MetaAdsConnection::query()->create([
            'tenant_id' => $tenant->id,
            'status' => 'active',
            'meta_user_id' => 'meta-user-1',
            'meta_user_name' => 'Meta User',
            'access_token' => 'long-token',
            'permissions' => [
                'ads_management' => 'granted',
                'ads_read' => 'granted',
                'business_management' => 'granted',
                'pages_show_list' => 'granted',
                'pages_read_engagement' => 'granted',
                'instagram_basic' => 'granted',
            ],
            'available_ad_accounts' => [[
                'id' => 'act_222',
                'account_id' => '222',
                'name' => 'Armenia Ads',
                'currency' => 'AMD',
            ]],
            'selected_ad_account_id' => 'act_222',
            'selected_ad_account_name' => 'Armenia Ads',
            'selected_ad_account_currency' => 'AMD',
            'selected_ad_account_timezone' => 'Asia/Yerevan',
            'selected_ad_account_status' => 1,
            'capabilities' => [
                'required_permissions_ready' => true,
                'account_selected' => true,
                'execution_allowed' => false,
            ],
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);

        Http::fake(fn (HttpRequest $request) =>
            $this->metaResponse($request)
        );

        $this->actingAs($user)
            ->postJson(
                '/api/v1/tenants/'.$tenant->slug.'/meta-ads/assets/refresh',
            )
            ->assertOk()
            ->assertJsonPath('data.selected_page.id', 'page-1')
            ->assertJsonPath('data.selected_page.instagram_actor.id', 'ig-1')
            ->assertJsonPath(
                'data.selected_page.instagram_actor.username',
                'muse_flower_shop',
            )
            ->assertJsonCount(2, 'data.available_pixels')
            ->assertJsonPath('data.selected_pixel', null)
            ->assertJsonPath('data.capabilities.page_actor_ready', true)
            ->assertJsonPath('data.capabilities.instagram_actor_ready', true)
            ->assertJsonPath('data.capabilities.pixel_ready', false)
            ->assertJsonPath('data.capabilities.execution_allowed', false);

        $this->actingAs($user)
            ->postJson(
                '/api/v1/tenants/'.$tenant->slug.'/meta-ads/assets/select-pixel',
                ['pixel_id' => 'pixel-2'],
            )
            ->assertOk()
            ->assertJsonPath('data.selected_pixel.id', 'pixel-2')
            ->assertJsonPath('data.capabilities.pixel_ready', true)
            ->assertJsonPath('data.capabilities.execution_allowed', false);

        $this->actingAs($user)
            ->getJson('/api/v1/tenants/'.$tenant->slug.'/meta-ads')
            ->assertOk()
            ->assertJsonPath('data.execution_assets.selected_page.id', 'page-1')
            ->assertJsonPath(
                'data.execution_assets.selected_page.instagram_actor.id',
                'ig-1',
            )
            ->assertJsonPath('data.execution_assets.selected_pixel.id', 'pixel-2')
            ->assertJsonPath(
                'data.execution_assets.capabilities.execution_allowed',
                false,
            );
    }

    public function test_workspace_can_store_its_own_meta_app_without_exposing_secret(): void
    {
        config()->set('social.meta_ads.client_id', null);
        config()->set('social.meta_ads.client_secret', null);

        [$user, $tenant] = $this->fixture('Muse Meta', 'muse-meta');

        $this->actingAs($user)
            ->getJson('/api/v1/tenants/'.$tenant->slug.'/meta-ads')
            ->assertOk()
            ->assertJsonPath('data.configured', false)
            ->assertJsonPath('data.app_configuration.mode', 'platform')
            ->assertJsonPath('data.app_configuration.platform_configured', false);

        $saved = $this->actingAs($user)
            ->putJson(
                '/api/v1/tenants/'.$tenant->slug.'/meta-ads/app-config',
                [
                    'mode' => 'custom',
                    'app_name' => 'Muse Flower Meta App',
                    'client_id' => '123456789012345',
                    'client_secret' => 'workspace-super-secret',
                ],
            )
            ->assertOk()
            ->assertJsonPath('data.configured', true)
            ->assertJsonPath('data.connected', false)
            ->assertJsonPath('data.app_configuration.mode', 'custom')
            ->assertJsonPath('data.app_configuration.app_name', 'Muse Flower Meta App')
            ->assertJsonPath('data.app_configuration.client_id', '123456789012345')
            ->assertJsonPath('data.app_configuration.secret_configured', true);

        $this->assertStringNotContainsString(
            'workspace-super-secret',
            $saved->getContent(),
        );

        $connection = MetaAdsConnection::query()
            ->where('tenant_id', $tenant->id)
            ->firstOrFail();

        $this->assertSame('workspace-super-secret', $connection->oauth_client_secret);
        $this->assertNotSame(
            'workspace-super-secret',
            (string) $connection->getRawOriginal('oauth_client_secret'),
        );

        $authorizationUrl = $this->actingAs($user)
            ->postJson(
                '/api/v1/tenants/'.$tenant->slug.'/meta-ads/connect',
                ['return_to' => '/dashboard/paid-growth'],
            )
            ->assertOk()
            ->json('data.authorization_url');

        parse_str((string) parse_url((string) $authorizationUrl, PHP_URL_QUERY), $query);
        $this->assertSame('123456789012345', $query['client_id'] ?? null);

        $this->actingAs($user)
            ->putJson(
                '/api/v1/tenants/'.$tenant->slug.'/meta-ads/app-config',
                ['mode' => 'platform'],
            )
            ->assertOk()
            ->assertJsonPath('data.configured', false)
            ->assertJsonPath('data.app_configuration.mode', 'platform')
            ->assertJsonPath('data.app_configuration.secret_configured', false);

        $connection->refresh();
        $this->assertNull($connection->oauth_client_id);
        $this->assertNull($connection->oauth_client_secret);
    }

    public function test_meta_ads_invalid_state_does_not_create_connection(): void
    {
        [, $tenant] = $this->fixture('Meta Safe', 'meta-safe');

        $response = $this->get(
            '/api/v1/integrations/meta-ads/callback?code=auth-code&state=invalid',
        );

        $response->assertRedirect(
            'https://app.example.test/dashboard/paid-growth?meta_ads=invalid_state',
        );

        $this->assertSame(
            0,
            MetaAdsConnection::query()
                ->where('tenant_id', $tenant->id)
                ->count(),
        );
    }

    public function test_meta_ads_connection_is_tenant_isolated(): void
    {
        [$firstUser, $first] = $this->fixture('First Meta', 'first-meta');
        [$secondUser, $second] = $this->fixture('Second Meta', 'second-meta');

        MetaAdsConnection::query()->create([
            'tenant_id' => $first->id,
            'status' => 'active',
            'meta_user_id' => 'meta-user-1',
            'meta_user_name' => 'Meta User',
            'access_token' => 'secret-token',
            'permissions' => [
                'ads_management' => 'granted',
                'ads_read' => 'granted',
            ],
            'available_ad_accounts' => [[
                'id' => 'act_111',
                'account_id' => '111',
                'name' => 'First Ads',
                'currency' => 'AMD',
            ]],
            'selected_ad_account_id' => 'act_111',
            'selected_ad_account_name' => 'First Ads',
            'selected_ad_account_currency' => 'AMD',
            'capabilities' => [
                'required_permissions_ready' => true,
                'account_selected' => true,
                'execution_allowed' => false,
            ],
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);

        $this->actingAs($firstUser)
            ->getJson('/api/v1/tenants/'.$first->slug.'/meta-ads')
            ->assertOk()
            ->assertJsonPath('data.connected', true);

        $this->actingAs($secondUser)
            ->getJson('/api/v1/tenants/'.$second->slug.'/meta-ads')
            ->assertOk()
            ->assertJsonPath('data.connected', false)
            ->assertJsonPath('data.selected_ad_account', null);
    }

    /** @return array{0:User,1:Tenant} */
    private function fixture(string $name, string $slug): array
    {
        $user = User::query()->create([
            'name' => $name.' Owner',
            'email' => $slug.'-'.uniqid().'@example.com',
            'password' => 'password-1234',
        ]);

        $tenant = Tenant::query()->create([
            'name' => $name,
            'slug' => $slug.'-'.uniqid(),
            'status' => 'active',
            'timezone' => 'Asia/Yerevan',
        ]);

        $tenant->users()->attach($user->id, ['role' => 'owner']);

        TenantSetting::query()->create([
            'tenant_id' => $tenant->id,
            'autopilot_enabled' => false,
            'publishing_enabled' => false,
            'approval_mode' => 'approval_required',
        ]);

        return [$user, $tenant];
    }

    private function metaResponse(HttpRequest $request)
    {
        $url = $request->url();

        if (str_contains($url, '/oauth/access_token')) {
            $data = $request->data();

            if (($data['grant_type'] ?? null) === 'fb_exchange_token') {
                return Http::response([
                    'access_token' => 'long-token',
                    'token_type' => 'bearer',
                    'expires_in' => 5184000,
                ], 200);
            }

            return Http::response([
                'access_token' => 'short-token',
                'token_type' => 'bearer',
                'expires_in' => 3600,
            ], 200);
        }

        if (str_contains($url, '/debug_token')) {
            return Http::response([
                'data' => [
                    'is_valid' => true,
                    'app_id' => 'meta-app-id',
                    'user_id' => 'meta-user-1',
                    'expires_at' => now()->addDays(60)->timestamp,
                    'data_access_expires_at' => now()->addDays(90)->timestamp,
                ],
            ], 200);
        }

        if (str_contains($url, '/me/permissions')) {
            return Http::response([
                'data' => [
                    ['permission' => 'ads_management', 'status' => 'granted'],
                    ['permission' => 'ads_read', 'status' => 'granted'],
                    ['permission' => 'business_management', 'status' => 'granted'],
                    ['permission' => 'pages_show_list', 'status' => 'granted'],
                    ['permission' => 'pages_read_engagement', 'status' => 'granted'],
                    ['permission' => 'instagram_basic', 'status' => 'granted'],
                ],
            ], 200);
        }

        if (str_contains($url, '/me/accounts')) {
            return Http::response([
                'data' => [[
                    'id' => 'page-1',
                    'name' => 'Muse Flowers',
                    'tasks' => ['ADVERTISE', 'ANALYZE', 'MANAGE'],
                    'instagram_business_account' => [
                        'id' => 'ig-1',
                    ],
                ]],
            ], 200);
        }

        if (str_contains($url, '/ig-1')) {
            return Http::response([
                'id' => 'ig-1',
                'username' => 'muse_flower_shop',
            ], 200);
        }

        if (str_contains($url, '/act_222/adspixels')) {
            return Http::response([
                'data' => [
                    [
                        'id' => 'pixel-1',
                        'name' => 'Primary Pixel',
                        'last_fired_time' => now()->subHour()->toIso8601String(),
                    ],
                    [
                        'id' => 'pixel-2',
                        'name' => 'Store Pixel',
                        'last_fired_time' => now()->subMinutes(5)->toIso8601String(),
                    ],
                ],
            ], 200);
        }

        if (str_contains($url, '/me/adaccounts')) {
            return Http::response([
                'data' => [
                    [
                        'id' => 'act_111',
                        'account_id' => '111',
                        'name' => 'Primary Ads',
                        'account_status' => 1,
                        'currency' => 'USD',
                        'timezone_name' => 'Asia/Yerevan',
                        'timezone_offset_hours_utc' => 4,
                        'disable_reason' => 0,
                    ],
                    [
                        'id' => 'act_222',
                        'account_id' => '222',
                        'name' => 'Armenia Ads',
                        'account_status' => 1,
                        'currency' => 'AMD',
                        'timezone_name' => 'Asia/Yerevan',
                        'timezone_offset_hours_utc' => 4,
                        'disable_reason' => 0,
                    ],
                ],
            ], 200);
        }

        if (str_contains($url, '/act_222')) {
            return Http::response([
                'id' => 'act_222',
                'account_id' => '222',
                'name' => 'Armenia Ads',
                'account_status' => 1,
                'currency' => 'AMD',
                'timezone_name' => 'Asia/Yerevan',
                'timezone_offset_hours_utc' => 4,
                'disable_reason' => 0,
            ], 200);
        }

        if (preg_match('~/v24\.0/me(?:\?|$)~', $url) === 1) {
            return Http::response([
                'id' => 'meta-user-1',
                'name' => 'Meta User',
            ], 200);
        }

        return Http::response([
            'error' => [
                'code' => 100,
                'message' => 'Unexpected test request: '.$url,
            ],
        ], 400);
    }
}
