<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Jobs\RunTenantAutopilotJob;
use App\Models\SocialAutopilotRun;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class StartTenantAutopilot
{
    public function __construct(
        private readonly ResolveTenantSmmCapabilities $capabilities,
    ) {}

    public function start(
        Tenant $tenant,
        string $trigger = 'schedule',
        array $request = [],
    ): SocialAutopilotRun {
        $resolved = $this->capabilities->resolve($tenant);

        if ($resolved['autopilot_enabled'] !== true) {
            throw new RuntimeException(
                'Autopilot is disabled for this tenant.',
            );
        }

        $missingStages = array_values(array_filter(
            $resolved['missing_autopilot_stages'] ?? [],
            static fn (mixed $stage): bool =>
                is_string($stage) && $stage !== '',
        ));

        if ($missingStages !== []) {
            throw new RuntimeException(
                'Autopilot prerequisites are not ready: '
                .implode(', ', $missingStages).'.',
            );
        }

        $created = false;

        $run = DB::transaction(function () use (
            $tenant,
            $trigger,
            $request,
            $resolved,
            &$created,
        ): SocialAutopilotRun {
            Tenant::query()
                ->whereKey($tenant->id)
                ->lockForUpdate()
                ->firstOrFail();

            $active = SocialAutopilotRun::query()
                ->where('tenant_id', $tenant->id)
                ->whereIn('status', ['queued', 'running', 'waiting_for_asset'])
                ->latest('id')
                ->first();

            if ($active) {
                return $active;
            }

            $created = true;

            $run = SocialAutopilotRun::query()->create([
                'tenant_id' => $tenant->id,
                'status' => 'queued',
                'trigger' => mb_substr(trim($trigger), 0, 32),
                'mode' => (string) $resolved['mode'],
                'capability_snapshot' => $resolved,
                'request' => $request,
            ]);

            $stages = [
                10 => 'instagram_sync',
                15 => 'trend_intelligence',
                18 => 'market_intelligence',
                20 => 'learning',
                25 => 'revenue_intelligence',
                30 => 'director',
                35 => 'asset_check',
                40 => 'campaign',
                50 => 'creator_critic',
                60 => 'calendar',
                70 => 'visual',
                80 => 'approval',
                90 => 'publisher_ready',
            ];

            foreach ($stages as $sequence => $stage) {
                $run->steps()->create([
                    'tenant_id' => $tenant->id,
                    'sequence' => $sequence,
                    'stage' => $stage,
                    'status' => 'pending',
                ]);
            }

            return $run;
        });

        if ($created) {
            RunTenantAutopilotJob::dispatch(
                (int) $tenant->id,
                (int) $run->id,
            );
        }

        return $run->load('steps');
    }
}
