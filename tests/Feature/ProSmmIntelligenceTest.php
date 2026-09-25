<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\BusinessProfile;
use App\Models\SmmDirectorRun;
use App\Models\SocialAudienceSignal;
use App\Models\SocialConnection;
use App\Models\SocialContentDraft;
use App\Models\SocialContentGenerationRun;
use App\Models\SocialMediaInsightSnapshot;
use App\Models\SocialMediaItem;
use App\Models\Tenant;
use App\Models\TenantSetting;
use App\Services\Social\BuildTenantAudienceIntelligence;
use App\Services\Social\BuildTenantSmmBriefing;
use App\Services\Social\TenantContentFatigue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

final class ProSmmIntelligenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_semantic_fatigue_is_cross_language_but_tenant_scoped(): void
    {
        $tenantA = $this->tenant('Tour Armenia', 'tour-armenia');
        $tenantB = $this->tenant('Flower Shop', 'flower-shop');

        $draftA1 = $this->draft($tenantA, 'en', [
            'theme' => 'private tour planning',
            'angle_family' => 'stress free itinerary planning',
            'hook_family' => 'question',
            'benefit_family' => 'confidence',
            'cta_family' => 'contact',
            'semantic_summary' => 'Help travelers plan a private Armenia itinerary with confidence.',
            'semantic_tags' => ['private tour', 'trip planning', 'confidence', 'armenia'],
        ]);

        $fatigue = app(TenantContentFatigue::class);
        $fatigue->storeDraft($tenantA, $draftA1);

        $draftA2 = $this->draft($tenantA, 'ru', [
            'theme' => 'private tour planning',
            'angle_family' => 'stress free itinerary planning',
            'hook_family' => 'question',
            'benefit_family' => 'confidence',
            'cta_family' => 'contact',
            'semantic_summary' => 'Russian-language version of the same planning concept.',
            'semantic_tags' => ['private tour', 'trip planning', 'confidence', 'armenia'],
        ]);

        $assessmentA = $fatigue->assessDraft($tenantA, $draftA2);

        $this->assertSame('high', $assessmentA['level']);
        $this->assertGreaterThanOrEqual(75, $assessmentA['score']);
        $this->assertNotEmpty($assessmentA['matches']);

        $draftB = $this->draft($tenantB, 'en', [
            'theme' => 'private tour planning',
            'angle_family' => 'stress free itinerary planning',
            'hook_family' => 'question',
            'benefit_family' => 'confidence',
            'cta_family' => 'contact',
            'semantic_summary' => 'Same canonical fingerprint in another tenant.',
            'semantic_tags' => ['private tour', 'trip planning', 'confidence', 'armenia'],
        ]);

        $assessmentB = $fatigue->assessDraft($tenantB, $draftB);

        $this->assertSame('low', $assessmentB['level']);
        $this->assertSame(0, $assessmentB['score']);
        $this->assertSame([], $assessmentB['matches']);
    }

    public function test_audience_performance_patterns_are_isolated_per_tenant(): void
    {
        $tenantA = $this->tenant('Tour Armenia', 'tour-armenia');
        $tenantB = $this->tenant('Flower Shop', 'flower-shop');

        $connectionA = $this->connection($tenantA, 'tour_armenia_com');
        $connectionB = $this->connection($tenantB, 'flowers_example');

        for ($index = 1; $index <= 4; $index++) {
            $this->measuredSignal(
                $tenantA,
                $connectionA,
                'tour-'.$index,
                'planning',
                'consideration',
                300,
                30,
            );
        }

        for ($index = 1; $index <= 4; $index++) {
            $this->measuredSignal(
                $tenantB,
                $connectionB,
                'flower-'.$index,
                'trust',
                'trust',
                2000,
                200,
            );
        }

        $intelligence = app(BuildTenantAudienceIntelligence::class)->forPlanner($tenantA);

        $this->assertTrue($intelligence['enabled']);
        $this->assertSame(4, $intelligence['measured_posts']);
        $this->assertSame(1200, $intelligence['total_reach']);

        $planning = collect($intelligence['reliable_patterns'])
            ->first(fn (array $row): bool =>
                $row['dimension'] === 'primary_intent'
                && $row['value'] === 'planning'
            );

        $this->assertNotNull($planning);
        $this->assertSame('medium', $planning['confidence']);
        $this->assertSame(4, $planning['sample_size']);
        $this->assertSame(1200, $planning['total_reach']);

        $this->assertFalse(
            collect([...$intelligence['reliable_patterns'], ...$intelligence['provisional_patterns']])
                ->contains(fn (array $row): bool =>
                    $row['dimension'] === 'primary_intent'
                    && $row['value'] === 'trust'
                ),
        );
    }

    public function test_director_briefing_contains_new_professional_intelligence_layers(): void
    {
        $tenant = $this->tenant('Tour Armenia', 'tour-armenia');
        BusinessProfile::query()->create([
            'tenant_id' => $tenant->id,
            'business_name' => 'Tour Armenia',
            'industry' => 'Tourism',
            'languages' => ['en', 'ru', 'hy', 'fa'],
            'goals' => ['organic reach', 'qualified inquiries'],
        ]);

        $briefing = app(BuildTenantSmmBriefing::class)->build($tenant);

        $this->assertArrayHasKey('audience_intelligence', $briefing);
        $this->assertArrayHasKey('content_fatigue', $briefing);
        $this->assertArrayHasKey('agent_health', $briefing);
        $this->assertArrayHasKey('operations', $briefing);
        $this->assertArrayHasKey('conversation_intelligence', $briefing);
        $this->assertTrue($briefing['rules']['fatigue_high_similarity_requires_diversification']);
        $this->assertTrue($briefing['rules']['audience_patterns_are_content_level_not_demographic']);
    }

    private function tenant(string $name, string $slug): Tenant
    {
        $tenant = Tenant::query()->create([
            'name' => $name,
            'slug' => $slug,
            'status' => 'active',
            'timezone' => 'Asia/Yerevan',
        ]);

        TenantSetting::query()->create([
            'tenant_id' => $tenant->id,
            'content_fatigue_enabled' => true,
            'audience_intelligence_enabled' => true,
            'agent_health_enabled' => true,
        ]);

        return $tenant;
    }

    /** @param array<string,mixed> $semanticFingerprint */
    private function draft(Tenant $tenant, string $language, array $semanticFingerprint): SocialContentDraft
    {
        $director = SmmDirectorRun::query()->create([
            'tenant_id' => $tenant->id,
            'status' => 'completed',
            'result' => ['recommendations' => []],
            'completed_at' => now(),
        ]);

        $generation = SocialContentGenerationRun::query()->create([
            'tenant_id' => $tenant->id,
            'smm_director_run_id' => $director->id,
            'status' => 'completed',
            'completed_at' => now(),
        ]);

        return SocialContentDraft::query()->create([
            'tenant_id' => $tenant->id,
            'smm_director_run_id' => $director->id,
            'generation_run_id' => $generation->id,
            'draft_group_uuid' => (string) Str::uuid(),
            'version' => 1,
            'status' => 'approved',
            'language' => $language,
            'content_type' => 'carousel',
            'funnel_stage' => 'consideration',
            'target_audience' => 'People planning a trip',
            'content_pillar' => 'Planning',
            'angle' => 'Make trip planning feel easier',
            'hook' => 'Planning Armenia and not sure where to start?',
            'headline' => 'A simpler way to plan',
            'caption' => 'Useful planning guidance.',
            'cta' => 'Contact us',
            'hashtags' => ['#Armenia'],
            'visual_brief' => 'Editorial travel planning carousel.',
            'source_snapshot' => ['semantic_fingerprint' => $semanticFingerprint],
            'approved_at' => now(),
        ]);
    }

    private function connection(Tenant $tenant, string $username): SocialConnection
    {
        return SocialConnection::query()->create([
            'tenant_id' => $tenant->id,
            'platform' => 'instagram',
            'account_id' => (string) Str::uuid(),
            'username' => $username,
            'status' => 'active',
            'connected_at' => now(),
        ]);
    }

    private function measuredSignal(
        Tenant $tenant,
        SocialConnection $connection,
        string $externalId,
        string $intent,
        string $stage,
        int $reach,
        int $interactions,
    ): void {
        $media = SocialMediaItem::query()->create([
            'tenant_id' => $tenant->id,
            'social_connection_id' => $connection->id,
            'platform' => 'instagram',
            'external_id' => $externalId,
            'media_type' => 'IMAGE',
            'media_product_type' => 'FEED',
            'caption' => 'Example Instagram content',
            'published_at' => now()->subDays(2),
        ]);

        SocialMediaInsightSnapshot::query()->create([
            'tenant_id' => $tenant->id,
            'social_connection_id' => $connection->id,
            'social_media_item_id' => $media->id,
            'snapshot_hour' => now()->startOfHour(),
            'reach' => $reach,
            'views' => $reach,
            'likes' => $interactions,
            'comments' => 0,
            'saved' => 0,
            'shares' => 0,
            'total_interactions' => $interactions,
        ]);

        SocialAudienceSignal::query()->create([
            'tenant_id' => $tenant->id,
            'social_media_item_id' => $media->id,
            'locale' => 'en',
            'content_type' => 'photo',
            'primary_intent' => $intent,
            'funnel_stage' => $stage,
            'content_pillar' => 'planning',
            'hook_family' => 'question',
            'topic' => 'trip planning',
            'motivation' => 'confidence',
            'audience_tags' => ['planning'],
            'rationale' => 'Test classification.',
            'classification_source' => 'ai',
            'analyzed_at' => now(),
        ]);
    }
}
