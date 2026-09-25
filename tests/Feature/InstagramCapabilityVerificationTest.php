<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\SocialConnection;
use App\Models\Tenant;
use App\Services\Social\RefreshInstagramConnectionCapabilities;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class InstagramCapabilityVerificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_refresh_stores_only_effectively_verified_capabilities(): void
    {
        $this->configureInstagram();

        Http::fake([
            'https://graph.instagram.com/ig-1/subscribed_apps' => Http::response([
                'data' => [[
                    'subscribed_fields' => ['comments', 'messages'],
                ]],
            ], 200),
            'https://graph.instagram.com/ig-1/content_publishing_limit*' => Http::response([
                'data' => [[
                    'quota_usage' => 2,
                    'config' => [
                        'quota_total' => 100,
                        'quota_duration' => 86400,
                    ],
                ]],
            ], 200),
            'https://graph.instagram.com/me/media*' => Http::response([
                'data' => [['id' => 'media-1']],
            ], 200),
            'https://graph.instagram.com/media-1/insights*' => Http::response([
                'data' => [[
                    'name' => 'reach',
                    'values' => [['value' => 123]],
                ]],
            ], 200),
        ]);

        $connection = $this->connection('alpha', 'ig-1');

        $result = app(RefreshInstagramConnectionCapabilities::class)
            ->refresh($connection);

        $fresh = $connection->fresh();

        $this->assertSame([
            'instagram_business_basic',
            'instagram_business_manage_comments',
            'instagram_business_manage_messages',
            'instagram_business_content_publish',
            'instagram_business_manage_insights',
        ], $fresh->scopes);

        $this->assertTrue(
            $fresh->profile_data['verified_capabilities']['basic'],
        );
        $this->assertTrue(
            $fresh->profile_data['verified_capabilities']['manage_comments'],
        );
        $this->assertTrue(
            $fresh->profile_data['verified_capabilities']['manage_messages'],
        );
        $this->assertTrue(
            $fresh->profile_data['verified_capabilities']['content_publish'],
        );
        $this->assertTrue(
            $fresh->profile_data['verified_capabilities']['manage_insights'],
        );
        $this->assertSame(
            ['comments', 'messages'],
            $fresh->webhook_subscribed_fields,
        );
        $this->assertSame(
            2,
            $fresh->profile_data['capability_diagnostics']
                ['content_publishing_limit']['quota_usage'],
        );
        $this->assertSame(
            $fresh->scopes,
            $result['verified_scopes'],
        );
    }

    public function test_refresh_removes_publish_scope_when_read_only_publish_check_fails(): void
    {
        $this->configureInstagram();

        Http::fake([
            'https://graph.instagram.com/ig-2/subscribed_apps' => Http::response([
                'data' => [[
                    'subscribed_fields' => ['comments', 'messages'],
                ]],
            ], 200),
            'https://graph.instagram.com/ig-2/content_publishing_limit*' => Http::response([
                'error' => [
                    'message' => 'Unsupported request or missing permission.',
                    'type' => 'OAuthException',
                    'code' => 200,
                ],
            ], 400),
            'https://graph.instagram.com/me/media*' => Http::response([
                'data' => [['id' => 'media-2']],
            ], 200),
            'https://graph.instagram.com/media-2/insights*' => Http::response([
                'data' => [[
                    'name' => 'reach',
                    'values' => [['value' => 99]],
                ]],
            ], 200),
        ]);

        $connection = $this->connection('beta', 'ig-2', [
            'instagram_business_basic',
            'instagram_business_content_publish',
            'instagram_business_manage_insights',
            'instagram_business_manage_comments',
            'instagram_business_manage_messages',
        ]);

        app(RefreshInstagramConnectionCapabilities::class)
            ->refresh($connection);

        $fresh = $connection->fresh();

        $this->assertSame([
            'instagram_business_basic',
            'instagram_business_manage_comments',
            'instagram_business_manage_messages',
            'instagram_business_manage_insights',
        ], $fresh->scopes);

        $this->assertFalse(
            $fresh->profile_data['verified_capabilities']['content_publish'],
        );
        $this->assertFalse(
            $fresh->profile_data['capability_diagnostics']
                ['content_publishing_limit']['verified'],
        );
        $this->assertSame(
            400,
            $fresh->profile_data['capability_diagnostics']
                ['content_publishing_limit']['http_status'],
        );
    }

    public function test_refresh_removes_insights_scope_when_media_insights_probe_fails(): void
    {
        $this->configureInstagram();

        Http::fake([
            'https://graph.instagram.com/ig-3/subscribed_apps' => Http::response([
                'data' => [[
                    'subscribed_fields' => ['comments', 'messages'],
                ]],
            ], 200),
            'https://graph.instagram.com/ig-3/content_publishing_limit*' => Http::response([
                'data' => [[
                    'quota_usage' => 1,
                    'config' => [
                        'quota_total' => 100,
                        'quota_duration' => 86400,
                    ],
                ]],
            ], 200),
            'https://graph.instagram.com/me/media*' => Http::response([
                'data' => [['id' => 'media-3']],
            ], 200),
            'https://graph.instagram.com/media-3/insights*' => Http::response([
                'error' => [
                    'message' => 'Application does not have permission for this action',
                    'type' => 'IGApiException',
                    'code' => 10,
                ],
            ], 403),
        ]);

        $connection = $this->connection('gamma', 'ig-3', [
            'instagram_business_basic',
            'instagram_business_content_publish',
            'instagram_business_manage_insights',
        ]);

        app(RefreshInstagramConnectionCapabilities::class)
            ->refresh($connection);

        $fresh = $connection->fresh();

        $this->assertNotContains(
            'instagram_business_manage_insights',
            $fresh->scopes,
        );
        $this->assertFalse(
            $fresh->profile_data['verified_capabilities']['manage_insights'],
        );
        $this->assertSame(
            403,
            $fresh->profile_data['capability_diagnostics']
                ['media_insights']['http_status'],
        );
    }

    private function configureInstagram(): void
    {
        config()->set(
            'app.key',
            'base64:'.base64_encode(str_repeat('k', 32)),
        );
        config()->set(
            'social.instagram.graph_base_url',
            'https://graph.instagram.com',
        );
        config()->set('social.instagram.graph_version', '');
        config()->set('social.instagram.scopes', [
            'instagram_business_basic',
            'instagram_business_content_publish',
            'instagram_business_manage_comments',
            'instagram_business_manage_messages',
        ]);
    }

    /**
     * @param list<string> $scopes
     */
    private function connection(
        string $slug,
        string $accountId,
        array $scopes = [],
    ): SocialConnection {
        $tenant = Tenant::query()->create([
            'name' => ucfirst($slug),
            'slug' => $slug,
            'status' => 'active',
            'timezone' => 'Asia/Yerevan',
        ]);

        return SocialConnection::query()->create([
            'tenant_id' => $tenant->id,
            'platform' => 'instagram',
            'account_id' => $accountId,
            'username' => $slug.'_instagram',
            'access_token' => 'test-access-token',
            'scopes' => $scopes,
            'profile_data' => [],
            'status' => 'active',
            'connected_at' => now(),
            'token_expires_at' => now()->addDay(),
        ]);
    }
}
