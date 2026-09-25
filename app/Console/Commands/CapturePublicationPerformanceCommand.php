<?php
declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\SocialConnection;
use App\Models\Tenant;
use App\Services\Social\CapturePublicationPerformanceCheckpoints;
use Illuminate\Console\Command;

final class CapturePublicationPerformanceCommand extends Command
{
    protected $signature = 'social:capture-performance {--tenant=} {--limit=100}';
    protected $description = 'Capture due 1h, 24h, 72h and 7d performance checkpoints for published Instagram content.';

    public function handle(
        CapturePublicationPerformanceCheckpoints $checkpoints,
    ): int {
        $limit = max(1, min(500, (int) $this->option('limit')));

        $tenantIds = SocialConnection::query()
            ->where('platform', 'instagram')
            ->where('status', 'active')
            ->when(
                $this->option('tenant'),
                fn ($query, $tenant) => $query->where('tenant_id', (int) $tenant),
            )
            ->pluck('tenant_id')
            ->unique()
            ->values();

        $totals = [
            'tenants' => 0,
            'publications' => 0,
            'linked' => 0,
            'captured' => 0,
            'pending_insights' => 0,
            'already_captured' => 0,
        ];

        foreach ($tenantIds as $tenantId) {
            $tenant = Tenant::query()
                ->where('status', 'active')
                ->find((int) $tenantId);

            if (! $tenant) {
                continue;
            }

            $result = $checkpoints->captureForTenant($tenant, $limit);

            $totals['tenants']++;
            foreach ([
                'publications',
                'linked',
                'captured',
                'pending_insights',
                'already_captured',
            ] as $key) {
                $totals[$key] += (int) ($result[$key] ?? 0);
            }

            $this->line(sprintf(
                '[tenant %d] publications=%d linked=%d captured=%d pending=%d existing=%d',
                $tenant->id,
                $result['publications'],
                $result['linked'],
                $result['captured'],
                $result['pending_insights'],
                $result['already_captured'],
            ));
        }

        $this->info(sprintf(
            'Performance checkpoints: %d tenant(s), %d captured, %d pending insights, %d already captured.',
            $totals['tenants'],
            $totals['captured'],
            $totals['pending_insights'],
            $totals['already_captured'],
        ));

        return self::SUCCESS;
    }
}
