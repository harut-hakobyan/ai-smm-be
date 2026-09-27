<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RunTenantAutopilotJob;
use App\Models\SmmDirectorRun;
use App\Models\SocialAssetRequest;
use App\Models\SocialAutopilotRun;
use App\Models\SocialAutopilotStep;
use App\Models\SocialSourceAsset;
use App\Models\Tenant;
use App\Services\Social\DeclineDirectorAssetRequest;
use App\Services\Social\EvaluateDirectorAssetRequirements;
use App\Services\Social\FulfillDirectorAssetRequests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

final class DirectorAssetRequestTest extends TestCase
{
    use RefreshDatabase;

    public function test_missing_director_media_pauses_then_matching_analysis_resumes_same_run(): void
    {
        Bus::fake();
        [$tenant, $run, $director, $step] = $this->fixture();
        $result = app(EvaluateDirectorAssetRequirements::class)->evaluate(
            $tenant,
            $run,
            $step,
            $director,
        );

        $this->assertSame('waiting_for_asset', $result['_step_status']);
        $this->assertSame(1, $result['waiting']);

        $request = SocialAssetRequest::query()->firstOrFail();
        $this->assertSame('roses', $request->subject);
        $this->assertSame(2, $request->quantity);

        $step->forceFill([
            'status' => 'waiting_for_asset',
            'result' => $result,
            'started_at' => now(),
        ])->save();
        $run->forceFill(['status' => 'waiting_for_asset'])->save();

        $first = $this->roseAsset($tenant, 'rose-one.jpg');
        app(FulfillDirectorAssetRequests::class)->evaluateAsset($first);

        $request->refresh();
        $this->assertSame('waiting', $request->status);
        $this->assertSame([$first->id], $request->fulfilled_asset_ids);
        $this->assertSame('waiting_for_asset', $run->fresh()->status);
        $second = $this->roseAsset($tenant, 'rose-two.jpg');
        app(FulfillDirectorAssetRequests::class)->evaluateAsset($second);

        $request->refresh();
        $this->assertSame('fulfilled', $request->status);
        $this->assertCount(2, $request->fulfilled_asset_ids);
        $this->assertSame('queued', $run->fresh()->status);
        $this->assertSame('completed', $step->fresh()->status);

        Bus::assertDispatched(
            RunTenantAutopilotJob::class,
            static fn (RunTenantAutopilotJob $job): bool =>
                $job->tenantId === $tenant->id
                && $job->runId === $run->id,
        );
    }

    public function test_cant_provide_declines_request_and_requeues_director_for_replan(): void
    {
        Bus::fake();
        [$tenant, $run, $director, $step, $directorStep] = $this->fixture();

        $result = app(EvaluateDirectorAssetRequirements::class)->evaluate(
            $tenant,
            $run,
            $step,
            $director,
        );
        $request = SocialAssetRequest::query()->firstOrFail();

        $step->forceFill([
            'status' => 'waiting_for_asset',
            'result' => $result,
        ])->save();
        $run->forceFill(['status' => 'waiting_for_asset'])->save();
        app(DeclineDirectorAssetRequest::class)->decline(
            $tenant,
            $request,
            55,
        );

        $request->refresh();
        $run->refresh();
        $step->refresh();
        $directorStep->refresh();

        $this->assertSame('declined', $request->status);
        $this->assertSame('queued', $run->status);
        $this->assertSame('roses', $run->request['asset_replan_context']['unavailable_subject']);
        $this->assertSame(55, $run->request['asset_replan_context']['declined_by_user_id']);
        $this->assertSame('pending', $directorStep->status);
        $this->assertArrayNotHasKey('director_run_id', $directorStep->request);
        $this->assertSame('pending', $step->status);

        Bus::assertDispatched(
            RunTenantAutopilotJob::class,
            static fn (RunTenantAutopilotJob $job): bool =>
                $job->tenantId === $tenant->id
                && $job->runId === $run->id,
        );
    }

    /** @return array{0:Tenant,1:SocialAutopilotRun,2:SmmDirectorRun,3:SocialAutopilotStep,4:SocialAutopilotStep} */
    private function fixture(): array
    {
        $tenant = Tenant::query()->create([
            'name' => 'Muse Flower',
            'slug' => 'muse-'.uniqid(),
            'status' => 'active',
            'timezone' => 'Asia/Yerevan',
        ]);

        $run = SocialAutopilotRun::query()->create([
            'tenant_id' => $tenant->id,
            'status' => 'running',
            'trigger' => 'test',
            'mode' => 'autopilot',
            'request' => ['source' => 'asset-request-test'],
            'started_at' => now(),
        ]);

        $director = SmmDirectorRun::query()->create([
            'tenant_id' => $tenant->id,
            'status' => 'completed',
            'request' => ['trigger' => 'autopilot'],
            'result' => [
                'recommendations' => [[
                    'content_type' => 'carousel',
                    'angle' => 'Rose-led buying intent',
                    'required_media' => [[
                        'subject' => 'roses',
                        'asset_type' => 'image',
                        'min_count' => 2,
                        'rationale' => 'Trend and performance signals favor rose content.',
                        'match_terms' => ['rose', 'roses', 'rose bouquet'],
                    ]],
                ]],
            ],
            'completed_at' => now(),
        ]);
        $directorStep = SocialAutopilotStep::query()->create([
            'tenant_id' => $tenant->id,
            'social_autopilot_run_id' => $run->id,
            'sequence' => 30,
            'stage' => 'director',
            'status' => 'completed',
            'attempt' => 1,
            'request' => ['director_run_id' => $director->id],
            'result' => ['director_run_id' => $director->id],
            'completed_at' => now(),
        ]);

        $assetStep = SocialAutopilotStep::query()->create([
            'tenant_id' => $tenant->id,
            'social_autopilot_run_id' => $run->id,
            'sequence' => 35,
            'stage' => 'asset_check',
            'status' => 'running',
            'attempt' => 1,
            'request' => [],
            'started_at' => now(),
        ]);

        SocialAutopilotStep::query()->create([
            'tenant_id' => $tenant->id,
            'social_autopilot_run_id' => $run->id,
            'sequence' => 40,
            'stage' => 'campaign',
            'status' => 'pending',
            'attempt' => 0,
        ]);

        return [$tenant, $run, $director, $assetStep, $directorStep];
    }
    private function roseAsset(Tenant $tenant, string $name): SocialSourceAsset
    {
        return SocialSourceAsset::query()->create([
            'tenant_id' => $tenant->id,
            'status' => 'active',
            'ai_enabled' => true,
            'asset_type' => 'image',
            'source_type' => 'upload',
            'disk' => 'local',
            'path' => 'social-source-assets/'.$tenant->id.'/'.$name,
            'original_name' => $name,
            'mime_type' => 'image/jpeg',
            'bytes' => 1234,
            'orientation' => 'vertical',
            'title' => 'Fresh rose bouquet',
            'tags' => ['flowers', 'roses'],
            'metadata' => [
                'image_profile' => [
                    'profile_version' => 3,
                    'confidence' => 'high',
                    'summary' => 'A fresh bouquet of red roses.',
                    'domain_summary' => 'Rose bouquet offered by the flower shop.',
                    'tags' => ['rose', 'bouquet'],
                    'business_entities' => [[
                        'category' => 'flower_type',
                        'name' => 'rose',
                        'confidence' => 'high',
                        'prominence' => 'primary',
                        'evidence' => 'Visible rose blooms.',
                    ]],
                ],
            ],
            'usage_count' => 0,
        ]);
    }
}
