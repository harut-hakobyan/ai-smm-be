<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\SmmDirectorRun;
use App\Models\SocialContentDraft;
use App\Models\SocialContentGenerationRun;
use App\Models\Tenant;
use App\Services\Social\BuildTenantAgentHealth;
use App\Services\Social\BuildTenantContentFatigue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

final class SmartSmmIntelligenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_content_fatigue_is_strictly_tenant_scoped(): void
    {
        $alpha = $this->tenant('alpha');
        $beta = $this->tenant('beta');

        $this->draft(
            $beta,
            'destination inspiration',
            'hidden places and local atmosphere',
        );

        $fatigue = app(BuildTenantContentFatigue::class);

        $this->assertSame(0, $fatigue->build($alpha)['sample_size']);
        $this->assertSame(1, $fatigue->build($beta)['sample_size']);

        $this->draft(
            $alpha,
            'destination inspiration',
            'hidden places and local atmosphere',
        );

        $assessment = $fatigue->assessRecommendation($alpha, [
            'content_pillar' => 'destination inspiration',
            'angle' => 'hidden places and local atmosphere',
            'funnel_stage' => 'discovery',
            'content_type' => 'photo',
            'language' => 'en',
            'target_audience' => 'people planning a trip',
        ]);

        $this->assertContains($assessment['level'], ['medium', 'high']);
        $this->assertGreaterThan(0, $assessment['score_percent']);

        foreach ($assessment['matches'] as $match) {
            $this->assertSame(
                $alpha->id,
                SocialContentDraft::query()->findOrFail($match['draft_id'])->tenant_id,
            );
        }
    }

    public function test_agent_health_is_strictly_tenant_scoped(): void
    {
        $alpha = $this->tenant('alpha');
        $beta = $this->tenant('beta');

        SmmDirectorRun::query()->create([
            'tenant_id' => $alpha->id,
            'status' => 'completed',
            'request' => ['trigger' => 'test'],
            'result' => ['status' => 'ready'],
            'completed_at' => now(),
        ]);

        SmmDirectorRun::query()->create([
            'tenant_id' => $beta->id,
            'status' => 'failed',
            'request' => ['trigger' => 'test'],
            'error' => 'foreign tenant failure',
            'completed_at' => now(),
        ]);

        $health = app(BuildTenantAgentHealth::class)->build($alpha);
        $director = collect($health['agents'])->firstWhere('id', 'director');

        $this->assertIsArray($director);
        $this->assertSame(1, $director['metrics']['runs']);
        $this->assertSame(0, $director['metrics']['failed']);
        $this->assertSame('healthy', $director['status']);
    }

    private function tenant(string $slug): Tenant
    {
        return Tenant::query()->create([
            'name' => ucfirst($slug),
            'slug' => $slug,
            'status' => 'active',
            'timezone' => 'Asia/Yerevan',
        ]);
    }

    private function draft(Tenant $tenant, string $pillar, string $angle): SocialContentDraft
    {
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

        return SocialContentDraft::query()->create([
            'tenant_id' => $tenant->id,
            'smm_director_run_id' => $director->id,
            'generation_run_id' => $generation->id,
            'draft_group_uuid' => (string) Str::uuid(),
            'version' => 1,
            'status' => 'approved',
            'language' => 'en',
            'content_type' => 'photo',
            'funnel_stage' => 'discovery',
            'target_audience' => 'people planning a trip',
            'content_pillar' => $pillar,
            'angle' => $angle,
            'hook' => 'Discover something different',
            'headline' => 'A fresh idea',
            'caption' => 'Useful content for the audience.',
            'cta' => 'Learn more',
            'hashtags' => ['#example'],
            'visual_brief' => 'Editorial travel visual.',
            'source_snapshot' => [],
            'approved_at' => now(),
        ]);
    }
}
