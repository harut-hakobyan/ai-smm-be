<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\SmmDirectorRun;
use App\Models\SocialConnection;
use App\Models\SocialContentCalendarItem;
use App\Models\SocialContentCalendarPlan;
use App\Models\SocialContentDraft;
use App\Models\SocialContentGenerationRun;
use App\Models\SocialPublication;
use App\Models\SocialVisualAsset;
use App\Models\SocialVisualGenerationRun;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Services\Social\PublishInstagramCarousel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Tests\TestCase;

final class CarouselPublishingTest extends TestCase
{
    use RefreshDatabase;

    public function test_carousel_publisher_creates_ordered_children_parent_and_publishes_once(): void
    {
        $fixture = $this->fixture('carousel-publish');

        config()->set('social.publish_enabled', true);
        config()->set('social.instagram.graph_base_url', 'https://graph.instagram.test');
        config()->set('social.instagram.graph_version', '');

        $childCounter = 0;
        $parentChildren = null;
        $publishCalls = 0;

        Http::fake(function (Request $request) use (
            &$childCounter,
            &$parentChildren,
            &$publishCalls,
        ) {
            $url = $request->url();
            $path = (string) parse_url($url, PHP_URL_PATH);
            $data = $request->data();

            if (str_ends_with($path, '/ig-'.$this->tenantId().'/media')
                && isset($data['image_url'])) {
                $childCounter++;

                $this->assertSame('true', (string) ($data['is_carousel_item'] ?? ''));

                return Http::response([
                    'id' => 'child-'.$childCounter,
                ], 200);
            }

            if (str_ends_with($path, '/ig-'.$this->tenantId().'/media')
                && ($data['media_type'] ?? null) === 'CAROUSEL') {
                $parentChildren = (string) ($data['children'] ?? '');

                return Http::response([
                    'id' => 'carousel-parent',
                ], 200);
            }

            if (str_ends_with($path, '/media_publish')) {
                $publishCalls++;
                $this->assertSame(
                    'carousel-parent',
                    (string) ($data['creation_id'] ?? ''),
                );

                return Http::response([
                    'id' => 'published-carousel',
                ], 200);
            }

            if (str_ends_with($path, '/published-carousel')) {
                return Http::response([
                    'id' => 'published-carousel',
                    'permalink' => 'https://www.instagram.com/p/test-carousel/',
                    'timestamp' => now()->toIso8601String(),
                ], 200);
            }

            if (preg_match(
                '#/(child-[1-4]|carousel-parent)$#',
                $path,
            ) === 1) {
                return Http::response([
                    'status_code' => 'FINISHED',
                    'status' => 'Finished',
                ], 200);
            }

            return Http::response([
                'error' => [
                    'message' => 'Unexpected test request: '.$url,
                ],
            ], 500);
        });

        $published = app(PublishInstagramCarousel::class)->publish(
            $fixture['publication'],
        );

        $this->assertSame(4, $childCounter);
        $this->assertSame(
            'child-1,child-2,child-3,child-4',
            $parentChildren,
        );
        $this->assertSame(1, $publishCalls);
        $this->assertSame('published', $published->status);
        $this->assertSame(
            'published-carousel',
            $published->instagram_media_id,
        );
        $this->assertSame(
            'https://www.instagram.com/p/test-carousel/',
            $published->permalink,
        );
        $this->assertSame(
            ['child-1', 'child-2', 'child-3', 'child-4'],
            collect(
                $published->carousel_state['child_containers'] ?? [],
            )->pluck('container_id')->values()->all(),
        );

        Http::assertSentCount(12);
    }

    public function test_signed_publish_asset_allows_manifest_child_and_rejects_unrelated_visual(): void
    {
        $fixture = $this->fixture('carousel-assets');

        $child = $fixture['assets']->get(1);

        $allowedUrl = URL::temporarySignedRoute(
            'instagram.publish.asset',
            now()->addMinutes(10),
            [
                'publication' => $fixture['publication']->id,
                'asset' => $child->id,
            ],
            absolute: false,
        );

        $this->get($allowedUrl)
            ->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg');

        $unrelated = SocialVisualAsset::query()->create([
            'tenant_id' => $fixture['tenant']->id,
            'visual_generation_run_id' => $fixture['visual_run']->id,
            'calendar_item_id' => $fixture['item']->id,
            'social_content_draft_id' => $fixture['draft']->id,
            'asset_group_uuid' => (string) Str::uuid(),
            'version' => 1,
            'status' => 'approved',
            'asset_type' => 'image',
            'purpose' => 'carousel_slide',
            'disk' => 'local',
            'path' => 'tests/unrelated.jpg',
            'mime_type' => 'image/jpeg',
            'width' => 1024,
            'height' => 1280,
            'bytes' => 2048,
            'model' => 'test-model',
            'prompt_hash' => hash('sha256', 'unrelated'),
            'metadata' => [
                'carousel_set_uuid' => (string) Str::uuid(),
                'slide_index' => 2,
            ],
            'generated_at' => now(),
            'approved_at' => now(),
        ]);

        Storage::disk('local')->put(
            $unrelated->path,
            str_repeat('x', 2048),
        );

        $blockedUrl = URL::temporarySignedRoute(
            'instagram.publish.asset',
            now()->addMinutes(10),
            [
                'publication' => $fixture['publication']->id,
                'asset' => $unrelated->id,
            ],
            absolute: false,
        );

        $this->get($blockedUrl)->assertNotFound();
    }

    /**
     * @return array{
     *   tenant:Tenant,
     *   item:SocialContentCalendarItem,
     *   draft:SocialContentDraft,
     *   visual_run:SocialVisualGenerationRun,
     *   assets:\Illuminate\Support\Collection<int,SocialVisualAsset>,
     *   publication:SocialPublication
     * }
     */
    private function fixture(string $slug): array
    {
        Storage::fake('local');

        config()->set(
            'app.key',
            'base64:'.base64_encode(str_repeat('k', 32)),
        );
        config()->set('app.url', 'https://api.example.test');

        $tenant = Tenant::query()->create([
            'name' => ucfirst($slug),
            'slug' => $slug,
            'status' => 'active',
            'timezone' => 'Asia/Yerevan',
        ]);

        $this->testTenantId = (int) $tenant->id;

        TenantSetting::query()->create([
            'tenant_id' => $tenant->id,
            'autopilot_enabled' => true,
            'publishing_enabled' => true,
            'approval_mode' => 'auto_publish',
        ]);

        $connection = SocialConnection::query()->create([
            'tenant_id' => $tenant->id,
            'platform' => 'instagram',
            'account_id' => 'ig-'.$tenant->id,
            'username' => 'tenant_'.$tenant->id,
            'access_token' => 'test-access-token',
            'scopes' => ['instagram_business_content_publish'],
            'status' => 'active',
            'connected_at' => now(),
            'token_expires_at' => now()->addDay(),
        ]);

        $director = SmmDirectorRun::query()->create([
            'tenant_id' => $tenant->id,
            'status' => 'completed',
            'request' => ['trigger' => 'test'],
            'result' => ['status' => 'ready'],
            'completed_at' => now(),
        ]);

        $generation = SocialContentGenerationRun::query()->create([
            'tenant_id' => $tenant->id,
            'smm_director_run_id' => $director->id,
            'status' => 'completed',
            'request' => ['trigger' => 'test'],
            'result' => ['approved' => 1],
            'completed_at' => now(),
        ]);

        $draft = SocialContentDraft::query()->create([
            'tenant_id' => $tenant->id,
            'smm_director_run_id' => $director->id,
            'generation_run_id' => $generation->id,
            'draft_group_uuid' => (string) Str::uuid(),
            'version' => 1,
            'status' => 'approved',
            'language' => 'en',
            'content_type' => 'carousel',
            'funnel_stage' => 'discovery',
            'target_audience' => 'prospective customers',
            'content_pillar' => 'education',
            'angle' => 'useful progression',
            'hook' => 'Four useful ideas',
            'headline' => 'Useful carousel',
            'caption' => 'Useful verified carousel content.',
            'cta' => 'Learn more',
            'hashtags' => ['#example'],
            'visual_brief' => 'Four coherent editorial slides.',
            'source_snapshot' => [],
            'approved_at' => now(),
        ]);

        $plan = SocialContentCalendarPlan::query()->create([
            'tenant_id' => $tenant->id,
            'smm_director_run_id' => $director->id,
            'generation_run_id' => $generation->id,
            'status' => 'active',
            'timezone' => $tenant->timezone,
            'starts_on' => now()->toDateString(),
            'ends_on' => now()->addDays(7)->toDateString(),
            'recommended_posts_per_week' => 3,
            'planned_items' => 1,
            'confidence' => 'medium',
            'rationale' => 'Test calendar.',
            'evidence' => [],
            'planning_snapshot' => [],
            'planned_at' => now(),
        ]);

        $item = SocialContentCalendarItem::query()->create([
            'tenant_id' => $tenant->id,
            'calendar_plan_id' => $plan->id,
            'social_content_draft_id' => $draft->id,
            'sequence' => 1,
            'planned_for' => now()->subMinute(),
            'status' => 'suggested',
            'approval_status' => 'pending',
            'slot_source' => 'baseline',
            'slot_confidence' => 'low',
            'rationale' => 'Test slot.',
            'evidence' => [],
        ]);

        $visualRun = SocialVisualGenerationRun::query()->create([
            'tenant_id' => $tenant->id,
            'calendar_plan_id' => $plan->id,
            'status' => 'completed',
            'request' => ['trigger' => 'test'],
            'result' => ['approved' => 4],
            'completed_at' => now(),
        ]);

        $setUuid = (string) Str::uuid();
        $assets = collect();

        for ($index = 1; $index <= 4; $index++) {
            $asset = SocialVisualAsset::query()->create([
                'tenant_id' => $tenant->id,
                'visual_generation_run_id' => $visualRun->id,
                'calendar_item_id' => $item->id,
                'social_content_draft_id' => $draft->id,
                'asset_group_uuid' => (string) Str::uuid(),
                'version' => 1,
                'status' => 'approved',
                'asset_type' => 'image',
                'purpose' => $index === 1
                    ? 'carousel_cover'
                    : 'carousel_slide',
                'disk' => 'local',
                'path' => 'tests/'.$slug.'/slide-'.$index.'.jpg',
                'mime_type' => 'image/jpeg',
                'width' => 1024,
                'height' => 1280,
                'bytes' => 2048,
                'model' => 'test-model',
                'prompt_hash' => hash('sha256', $slug.'-'.$index),
                'metadata' => [
                    'carousel_set_uuid' => $setUuid,
                    'slide_index' => $index,
                    'slide_count' => 4,
                ],
                'generated_at' => now(),
                'approved_at' => now(),
            ]);

            Storage::disk('local')->put(
                $asset->path,
                str_repeat((string) $index, 2048),
            );

            $assets->push($asset);
        }

        $assetIds = $assets
            ->pluck('id')
            ->map('intval')
            ->values()
            ->all();

        foreach ($assets as $asset) {
            $asset->forceFill([
                'metadata' => [
                    ...($asset->metadata ?? []),
                    'carousel_asset_ids' => $assetIds,
                ],
            ])->save();
        }

        $cover = $assets->first()->refresh();

        $item->forceFill([
            'approval_status' => 'approved',
            'locked_draft_id' => $draft->id,
            'locked_visual_asset_id' => $cover->id,
            'approved_at' => now(),
            'ready_to_publish_at' => now(),
        ])->save();

        $publication = SocialPublication::query()->create([
            'tenant_id' => $tenant->id,
            'calendar_item_id' => $item->id,
            'social_connection_id' => $connection->id,
            'locked_draft_id' => $draft->id,
            'locked_visual_asset_id' => $cover->id,
            'idempotency_key' => (string) Str::uuid(),
            'status' => 'pending',
            'scheduled_for' => $item->planned_for,
        ]);

        return compact(
            'tenant',
            'item',
            'draft',
            'visualRun',
            'assets',
            'publication',
        ) + ['visual_run' => $visualRun];
    }

    private int $testTenantId = 0;

    private function tenantId(): int
    {
        return $this->testTenantId;
    }
}
