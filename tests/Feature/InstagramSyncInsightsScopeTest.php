<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\SocialConnection;
use App\Models\SocialMediaInsightSnapshot;
use App\Models\SocialMediaItem;
use App\Models\Tenant;
use App\Services\Social\InstagramSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class InstagramSyncInsightsScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_sync_skips_insights_requests_when_effective_scope_is_missing(): void
    {
        config()->set(
            'app.key',
            'base64:'.base64_encode(str_repeat('k', 32)),
        );
        config()->set('app.timezone', 'Asia/Yerevan');

        Http::fake([
            'https://graph.instagram.com/me/media*' => Http::response([
                'data' => [[
                    'id' => 'media-1',
                    'caption' => 'Example post',
                    'media_type' => 'IMAGE',
                    'media_product_type' => 'FEED',
                    'media_url' => 'https://example.test/media.jpg',
                    'permalink' => 'https://instagram.com/p/example',
                    'timestamp' => '2026-09-25T19:16:09+00:00',
                    'username' => 'example_business',
                    'like_count' => 4,
                    'comments_count' => 1,
                ]],
            ], 200),
            'https://graph.instagram.com/me*' => Http::response([
                'id' => 'ig-1',
                'username' => 'example_business',
                'account_type' => 'BUSINESS',
            ], 200),
        ]);

        $tenant = Tenant::query()->create([
            'name' => 'Example',
            'slug' => 'example',
            'status' => 'active',
            'timezone' => 'Asia/Yerevan',
        ]);

        $connection = SocialConnection::query()->create([
            'tenant_id' => $tenant->id,
            'platform' => 'instagram',
            'account_id' => 'ig-1',
            'username' => 'example_business',
            'access_token' => 'test-access-token',
            'scopes' => [
                'instagram_business_basic',
                'instagram_business_content_publish',
            ],
            'profile_data' => [
                'requested_scopes' => [
                    'instagram_business_basic',
                    'instagram_business_manage_insights',
                ],
                'verified_capabilities' => [
                    'basic' => true,
                    'manage_insights' => false,
                ],
                'capability_diagnostics' => [
                    'media_insights' => [
                        'verified' => false,
                        'http_status' => 403,
                    ],
                ],
            ],
            'status' => 'active',
            'connected_at' => now(),
            'token_expires_at' => now()->addDay(),
        ]);

        $result = app(InstagramSyncService::class)->sync($connection);

        $this->assertSame(1, $result['synced_media']);
        $this->assertSame(0, $result['synced_insights']);
        $this->assertSame(0, $result['insight_warnings']);
        $this->assertFalse($result['insights_available']);
        $this->assertSame(1, $result['insights_skipped_missing_scope']);
        $this->assertSame(1, SocialMediaItem::query()->count());
        $this->assertSame(
            '2026-09-25T23:16:09+04:00',
            SocialMediaItem::query()->firstOrFail()->published_at?->toIso8601String(),
        );
        $this->assertSame(0, SocialMediaInsightSnapshot::query()->count());
        $fresh = $connection->fresh();

        $this->assertNull($fresh->sync_error);
        $this->assertSame(
            ['instagram_business_basic', 'instagram_business_manage_insights'],
            $fresh->profile_data['requested_scopes'],
        );
        $this->assertFalse(
            $fresh->profile_data['verified_capabilities']['manage_insights'],
        );
        $this->assertSame(
            403,
            $fresh->profile_data['capability_diagnostics']['media_insights']['http_status'],
        );
        $this->assertSame('example_business', $fresh->profile_data['username']);
        $this->assertSame('BUSINESS', $fresh->profile_data['account_type']);

        Http::assertNotSent(
            static fn (Request $request): bool =>
                str_contains($request->url(), '/insights'),
        );
    }
}
