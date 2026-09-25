<?php
declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\Social\RefreshTenantAudienceIntelligence;
use Illuminate\Console\Command;

final class RefreshAudienceIntelligenceCommand extends Command
{
    protected $signature = 'social:refresh-audience-intelligence {--tenant=} {--limit=8}';
    protected $description = 'Classify recent Instagram posts into tenant-scoped content/audience learning signals.';

    public function handle(RefreshTenantAudienceIntelligence $refresh): int
    {
        $limit = max(1, min(30, (int) $this->option('limit')));

        $tenants = Tenant::query()
            ->where('status', 'active')
            ->when(
                $this->option('tenant'),
                fn ($query, $tenantId) => $query->whereKey((int) $tenantId),
            )
            ->orderBy('id')
            ->get();

        $classified = 0;
        $failed = 0;

        foreach ($tenants as $tenant) {
            $result = $refresh->refresh($tenant, $limit);
            $classified += $result['classified'];
            $failed += $result['failed'];

            $this->line(
                sprintf(
                    'Tenant %d: classified=%d failed=%d skipped=%d',
                    $tenant->id,
                    $result['classified'],
                    $result['failed'],
                    $result['skipped'],
                ),
            );
        }

        $this->info("Audience intelligence refreshed: {$classified} classified; {$failed} failed.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
