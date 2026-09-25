<?php
declare(strict_types=1);

namespace App\Jobs;

use App\Models\SocialCampaignPlanRun;
use App\Models\Tenant;
use App\Services\Social\PlanTenantSocialCampaign;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Throwable;

final class PlanTenantSocialCampaignJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 180;

    public function __construct(
        public readonly int $tenantId,
        public readonly int $runId,
    ) {}

    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('social-campaign-plan-'.$this->tenantId))
                ->expireAfter(240),
        ];
    }

    public function handle(PlanTenantSocialCampaign $planner): void
    {
        $tenant = Tenant::query()->find($this->tenantId);
        $run = SocialCampaignPlanRun::query()
            ->where('tenant_id', $this->tenantId)
            ->whereKey($this->runId)
            ->first();

        if (! $tenant || ! $run || $run->status !== 'queued') {
            return;
        }

        $run->forceFill([
            'status' => 'running',
            'started_at' => now(),
            'error' => null,
        ])->save();

        try {
            $plan = $planner->plan($tenant);

            $run->forceFill([
                'status' => 'completed',
                'social_campaign_plan_id' => $plan->id,
                'result' => [
                    'campaign_id' => $plan->id,
                    'campaign_uuid' => $plan->uuid,
                    'name' => $plan->name,
                    'items' => $plan->items()->count(),
                    'confidence' => $plan->confidence,
                ],
                'completed_at' => now(),
            ])->save();
        } catch (Throwable $exception) {
            $run->forceFill([
                'status' => 'failed',
                'error' => mb_substr($exception->getMessage(), 0, 4000),
                'completed_at' => now(),
            ])->save();

            throw $exception;
        }
    }

    public function failed(?Throwable $exception): void
    {
        SocialCampaignPlanRun::query()
            ->where('tenant_id', $this->tenantId)
            ->whereKey($this->runId)
            ->whereNotIn('status', ['completed', 'failed'])
            ->update([
                'status' => 'failed',
                'error' => mb_substr(
                    $exception?->getMessage() ?? 'Campaign Planner job failed.',
                    0,
                    4000,
                ),
                'completed_at' => now(),
            ]);
    }
}
