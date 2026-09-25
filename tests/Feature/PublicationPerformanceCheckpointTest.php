<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\SmmDirectorRun;
use App\Models\SocialConnection;
use App\Models\SocialContentCalendarItem;
use App\Models\SocialContentCalendarPlan;
use App\Models\SocialContentDraft;
use App\Models\SocialContentGenerationRun;
use App\Models\SocialMediaInsightSnapshot;
use App\Models\SocialMediaItem;
use App\Models\SocialPublication;
use App\Models\SocialPublicationPerformanceSnapshot;
use App\Models\SocialVisualAsset;
use App\Models\SocialVisualGenerationRun;
use App\Models\Tenant;
use App\Services\Social\BuildTenantPublicationPerformanceIntelligence;
use App\Services\Social\CapturePublicationPerformanceCheckpoints;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

final class PublicationPerformanceCheckpointTest extends TestCase
{
    use RefreshDatabase;

    public function test_checkpoints_are_idempotent_and_preserve_deltas_and_lineage(): void
    {
        config()->set(
            'app.key',
            'base64:'.base64_encode(str_repeat('k', 32)),
        );

        $tenant = Tenant::query()->create([
            'name' => 'Performance Tenant',
            'slug' => 'performance-tenant',
            'status' => 'active',
            'timezone' => 'Asia/Yerevan',
        ]);

        $connection = SocialConnection::query()->create([
            'tenant_id' => $tenant->id,
            'platform' => 'instagram',
            'account_id' => 'ig-'.$tenant->id,
            'username' => 'performance_tenant',
            'access_token' => 'test-access-token',
            'scopes' => ['instagram_business_content_publish'],
            'status' => 'active',
            'connected_at' => now()->subDays(2),
            'token_expires_at' => now()->addDay(),
        ]);

        $director = SmmDirectorRun::query()->create([
            'tenant_id' => $tenant->id,
            'status' => 'completed',
            'request' => ['trigger' => 'autopilot'],
            'result' => ['status' => 'ready'],
            'completed_at' => now()->subDays(2),
        ]);

        $generation = SocialContentGenerationRun::query()->create([
            'tenant_id' => $tenant->id,
            'smm_director_run_id' => $director->id,
            'status' => 'completed',
            'request' => [
                'trigger' => 'autopilot',
                'autopilot_run_id' => 777,
                'autopilot_run_uuid' => (string) Str::uuid(),
            ],
            'result' => ['approved' => 1],
            'completed_at' => now()->subDays(2),
        ]);

        $draft = SocialContentDraft::query()->create([
            'tenant_id' => $tenant->id,
            'smm_director_run_id' => $director->id,
            'generation_run_id' => $generation->id,
            'draft_group_uuid' => (string) Str::uuid(),
            'version' => 1,
            'status' => 'approved',
            'language' => 'en',
            'content_type' => 'photo',
            'funnel_stage' => 'discovery',
            'target_audience' => 'prospective customers',
            'content_pillar' => 'education',
            'angle' => 'useful progression',
            'hook' => 'A useful idea',
            'headline' => 'Useful content',
            'caption' => 'Useful verified content.',
            'cta' => 'Learn more',
            'hashtags' => ['#example'],
            'visual_brief' => 'Editorial business image.',
            'source_snapshot' => [],
            'approved_at' => now()->subDays(2),
        ]);

        $plan = SocialContentCalendarPlan::query()->create([
            'tenant_id' => $tenant->id,
            'smm_director_run_id' => $director->id,
            'generation_run_id' => $generation->id,
            'status' => 'active',
            'timezone' => $tenant->timezone,
            'starts_on' => now()->subDays(2)->toDateString(),
            'ends_on' => now()->addDays(5)->toDateString(),
            'recommended_posts_per_week' => 3,
            'planned_items' => 1,
            'confidence' => 'medium',
            'rationale' => 'Performance checkpoint test.',
            'evidence' => [],
            'planning_snapshot' => [],
            'planned_at' => now()->subDays(2),
        ]);

        $publishedAt = now()->subHours(25)->startOfMinute();

        $item = SocialContentCalendarItem::query()->create([
            'tenant_id' => $tenant->id,
            'calendar_plan_id' => $plan->id,
            'social_content_draft_id' => $draft->id,
            'sequence' => 1,
            'planned_for' => $publishedAt,
            'status' => 'published',
            'approval_status' => 'approved',
            'slot_source' => 'learned',
            'slot_confidence' => 'medium',
            'rationale' => 'Measured slot.',
            'evidence' => [],
            'approved_at' => $publishedAt->copy()->subHour(),
            'ready_to_publish_at' => $publishedAt->copy()->subHour(),
        ]);

        $visualRun = SocialVisualGenerationRun::query()->create([
            'tenant_id' => $tenant->id,
            'calendar_plan_id' => $plan->id,
            'status' => 'completed',
            'request' => [
                'trigger' => 'autopilot',
                'autopilot_run_id' => 777,
            ],
            'result' => ['approved' => 1],
            'completed_at' => now()->subDays(2),
        ]);

        $visual = SocialVisualAsset::query()->create([
            'tenant_id' => $tenant->id,
            'visual_generation_run_id' => $visualRun->id,
            'calendar_item_id' => $item->id,
            'social_content_draft_id' => $draft->id,
            'asset_group_uuid' => (string) Str::uuid(),
            'version' => 1,
            'status' => 'approved',
            'asset_type' => 'image',
            'purpose' => 'post_image',
            'disk' => 'local',
            'path' => 'tests/performance/image.jpg',
            'mime_type' => 'image/jpeg',
            'width' => 1024,
            'height' => 1280,
            'bytes' => 2048,
            'model' => 'test-image-model',
            'prompt_hash' => hash('sha256', 'performance-image'),
            'metadata' => [],
            'generated_at' => now()->subDays(2),
            'approved_at' => now()->subDays(2),
        ]);

        $item->forceFill([
            'locked_draft_id' => $draft->id,
            'locked_visual_asset_id' => $visual->id,
        ])->save();

        $media = SocialMediaItem::query()->create([
            'tenant_id' => $tenant->id,
            'social_connection_id' => $connection->id,
            'platform' => 'instagram',
            'external_id' => 'ig-media-performance',
            'media_type' => 'IMAGE',
            'media_product_type' => 'FEED',
            'caption' => $draft->caption,
            'permalink' => 'https://www.instagram.com/p/performance-test/',
            'published_at' => $publishedAt,
            'like_count' => 80,
            'comments_count' => 10,
            'raw_payload' => [],
        ]);

        $publication = SocialPublication::query()->create([
            'tenant_id' => $tenant->id,
            'calendar_item_id' => $item->id,
            'social_connection_id' => $connection->id,
            'locked_draft_id' => $draft->id,
            'locked_visual_asset_id' => $visual->id,
            'idempotency_key' => (string) Str::uuid(),
            'status' => 'published',
            'scheduled_for' => $publishedAt,
            'instagram_media_id' => $media->external_id,
            'permalink' => $media->permalink,
            'published_at' => $publishedAt,
        ]);

        SocialMediaInsightSnapshot::query()->create([
            'tenant_id' => $tenant->id,
            'social_connection_id' => $connection->id,
            'social_media_item_id' => $media->id,
            'snapshot_hour' => $publishedAt->copy()->addHour(),
            'views' => 1200,
            'reach' => 1000,
            'likes' => 70,
            'comments' => 10,
            'saved' => 20,
            'shares' => 10,
            'total_interactions' => 100,
            'raw_payload' => [],
        ]);

        SocialMediaInsightSnapshot::query()->create([
            'tenant_id' => $tenant->id,
            'social_connection_id' => $connection->id,
            'social_media_item_id' => $media->id,
            'snapshot_hour' => $publishedAt->copy()->addHours(24),
            'views' => 2500,
            'reach' => 2000,
            'likes' => 170,
            'comments' => 20,
            'saved' => 50,
            'shares' => 40,
            'total_interactions' => 260,
            'raw_payload' => [],
        ]);

        $service = app(CapturePublicationPerformanceCheckpoints::class);

        $first = $service->captureForTenant($tenant);

        $this->assertSame(1, $first['publications']);
        $this->assertSame(1, $first['linked']);
        $this->assertSame(2, $first['captured']);
        $this->assertSame(0, $first['pending_insights']);
        $this->assertSame(0, $first['already_captured']);

        $publication->refresh();
        $this->assertSame($media->id, $publication->social_media_item_id);

        $snapshots = SocialPublicationPerformanceSnapshot::query()
            ->where('social_publication_id', $publication->id)
            ->orderBy('target_at')
            ->get();

        $this->assertCount(2, $snapshots);
        $this->assertSame(['1h', '24h'], $snapshots->pluck('checkpoint')->all());

        $oneHour = $snapshots->firstWhere('checkpoint', '1h');
        $day = $snapshots->firstWhere('checkpoint', '24h');

        $this->assertSame(1000, $oneHour?->reach);
        $this->assertSame(100, $oneHour?->total_interactions);
        $this->assertSame(10.0, $oneHour?->engagement_rate);
        $this->assertSame(2.0, $oneHour?->save_rate);
        $this->assertSame(1.0, $oneHour?->share_rate);
        $this->assertSame(1160.0, $oneHour?->signal_score);
        $this->assertSame([], $oneHour?->delta);

        $this->assertSame(2000, $day?->reach);
        $this->assertSame(260, $day?->total_interactions);
        $this->assertEquals(1000.0, $day?->delta['reach'] ?? null);
        $this->assertEquals(160.0, $day?->delta['total_interactions'] ?? null);
        $this->assertEquals(1280.0, $day?->delta['signal_score'] ?? null);

        $this->assertSame(
            777,
            $day?->lineage['draft']['autopilot_run_id'] ?? null,
        );
        $this->assertSame(
            $draft->id,
            $day?->lineage['draft']['id'] ?? null,
        );
        $this->assertSame(
            $visual->id,
            $day?->lineage['visual']['id'] ?? null,
        );
        $this->assertSame(
            $item->id,
            $day?->lineage['calendar']['item_id'] ?? null,
        );

        $intelligence = app(
            BuildTenantPublicationPerformanceIntelligence::class,
        )->build($tenant);

        $this->assertSame(1, $intelligence['publications']);
        $this->assertSame(2, $intelligence['snapshots']);

        $baselines = collect($intelligence['checkpoint_baselines'])
            ->keyBy('checkpoint');

        $this->assertSame(1160.0, $baselines['1h']['average_signal_score']);
        $this->assertSame(2440.0, $baselines['24h']['average_signal_score']);

        $contentTypePatterns = collect(
            $intelligence['provisional_patterns'],
        )
            ->where('dimension', 'content_type')
            ->where('value', 'photo')
            ->keyBy('checkpoint');

        $this->assertTrue($contentTypePatterns->has('1h'));
        $this->assertTrue($contentTypePatterns->has('24h'));
        $this->assertSame(
            1160.0,
            $contentTypePatterns['1h']['average_signal_score'],
        );
        $this->assertSame(
            2440.0,
            $contentTypePatterns['24h']['average_signal_score'],
        );

        $second = $service->captureForTenant($tenant);

        $this->assertSame(0, $second['captured']);
        $this->assertSame(2, $second['already_captured']);
        $this->assertSame(
            2,
            SocialPublicationPerformanceSnapshot::query()
                ->where('social_publication_id', $publication->id)
                ->count(),
        );
    }
}
