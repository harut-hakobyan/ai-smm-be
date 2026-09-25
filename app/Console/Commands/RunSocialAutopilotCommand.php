<?php
declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\SocialAutopilotRun;
use App\Models\SocialConnection;
use App\Models\SocialContentCalendarPlan;
use App\Models\Tenant;
use App\Services\Social\StartTenantAutopilot;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use RuntimeException;

final class RunSocialAutopilotCommand extends Command
{
    protected $signature = 'social:run-autopilot {--tenant=} {--force}';
    protected $description = 'Start tenant Smart SMM Autopilot only when fresh content supply is needed.';

    public function handle(StartTenantAutopilot $autopilot): int
    {
        $tenantId = $this->option('tenant');
        $force = (bool) $this->option('force');

        $tenants = Tenant::query()
            ->where('status', 'active')
            ->whereHas('settings', static fn ($query) =>
                $query->where('autopilot_enabled', true)
            )
            ->whereHas('socialConnections', static fn ($query) =>
                $query
                    ->where('platform', 'instagram')
                    ->where('status', 'active')
            )
            ->when(
                $tenantId,
                fn ($query, $tenant) => $query->whereKey((int) $tenant),
            )
            ->with('settings')
            ->orderBy('id')
            ->get();

        $started = 0;
        $skipped = 0;
        $failed = 0;

        foreach ($tenants as $tenant) {
            $eligibility = $this->eligibility($tenant, $force);

            if ($eligibility['eligible'] !== true) {
                $skipped++;
                $this->line(
                    "[tenant {$tenant->id}] skipped: {$eligibility['reason']}",
                );
                continue;
            }

            try {
                $run = $autopilot->start(
                    $tenant,
                    'schedule',
                    [
                        'eligibility' => $eligibility,
                        'scheduled_at' => now()->toIso8601String(),
                        'force' => $force,
                    ],
                );

                if (in_array($run->status, ['queued', 'running'], true)) {
                    $started++;
                    $this->info(
                        "[tenant {$tenant->id}] Autopilot run {$run->uuid}: {$run->status}.",
                    );
                } else {
                    $skipped++;
                    $this->line(
                        "[tenant {$tenant->id}] existing run {$run->uuid}: {$run->status}.",
                    );
                }
            } catch (RuntimeException $exception) {
                $failed++;
                $this->error(
                    "[tenant {$tenant->id}] ".$exception->getMessage(),
                );
            }
        }

        $this->info(
            "Autopilot eligibility: {$started} started, {$skipped} skipped, {$failed} failed.",
        );

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return array{
     *   eligible:bool,
     *   reason:string,
     *   future_items:int,
     *   active_plan_id:?int,
     *   active_plan_ends_on:?string,
     *   last_completed_run_id:?int
     * }
     */
    private function eligibility(
        Tenant $tenant,
        bool $force,
    ): array {
        $activeRun = SocialAutopilotRun::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('status', ['queued', 'running'])
            ->latest('id')
            ->first();

        if ($activeRun) {
            return [
                'eligible' => false,
                'reason' => 'an Autopilot run is already active',
                'future_items' => 0,
                'active_plan_id' => null,
                'active_plan_ends_on' => null,
                'last_completed_run_id' => null,
            ];
        }

        $latestCompleted = SocialAutopilotRun::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'completed')
            ->latest('completed_at')
            ->first();

        if (! $force
            && $latestCompleted?->completed_at
            && $latestCompleted->completed_at->isAfter(now()->subHours(6))) {
            return [
                'eligible' => false,
                'reason' => 'the latest successful Autopilot cycle is still inside the 6-hour cooldown',
                'future_items' => 0,
                'active_plan_id' => null,
                'active_plan_ends_on' => null,
                'last_completed_run_id' => $latestCompleted->id,
            ];
        }

        $plan = SocialContentCalendarPlan::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'active')
            ->withCount([
                'items as future_items_count' => static fn ($query) =>
                    $query
                        ->where('planned_for', '>', now())
                        ->where('status', '!=', 'published'),
            ])
            ->latest('id')
            ->first();

        if ($force) {
            return [
                'eligible' => true,
                'reason' => 'forced',
                'future_items' => (int) ($plan?->future_items_count ?? 0),
                'active_plan_id' => $plan?->id,
                'active_plan_ends_on' => $plan?->ends_on?->toDateString(),
                'last_completed_run_id' => $latestCompleted?->id,
            ];
        }

        if (! $plan) {
            return [
                'eligible' => true,
                'reason' => 'no active content calendar exists',
                'future_items' => 0,
                'active_plan_id' => null,
                'active_plan_ends_on' => null,
                'last_completed_run_id' => $latestCompleted?->id,
            ];
        }

        $futureItems = (int) $plan->future_items_count;
        $today = CarbonImmutable::now($tenant->timezone)->startOfDay();
        $nearEnd = ! $plan->ends_on
            || $plan->ends_on->lessThanOrEqualTo($today->addDays(2));

        if ($futureItems < 2) {
            return [
                'eligible' => true,
                'reason' => 'fewer than 2 future calendar items remain',
                'future_items' => $futureItems,
                'active_plan_id' => $plan->id,
                'active_plan_ends_on' => $plan->ends_on?->toDateString(),
                'last_completed_run_id' => $latestCompleted?->id,
            ];
        }

        if ($nearEnd) {
            return [
                'eligible' => true,
                'reason' => 'the active content calendar is within 2 days of ending',
                'future_items' => $futureItems,
                'active_plan_id' => $plan->id,
                'active_plan_ends_on' => $plan->ends_on?->toDateString(),
                'last_completed_run_id' => $latestCompleted?->id,
            ];
        }

        return [
            'eligible' => false,
            'reason' => 'the active calendar still has enough future content',
            'future_items' => $futureItems,
            'active_plan_id' => $plan->id,
            'active_plan_ends_on' => $plan->ends_on?->toDateString(),
            'last_completed_run_id' => $latestCompleted?->id,
        ];
    }
}
