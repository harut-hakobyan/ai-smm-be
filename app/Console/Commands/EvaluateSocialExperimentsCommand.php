<?php
declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Social\EvaluateTenantSocialExperiments;
use Illuminate\Console\Command;

final class EvaluateSocialExperimentsCommand extends Command
{
    protected $signature = 'social:evaluate-experiments {--tenant=}';
    protected $description = 'Evaluate tenant Smart SMM experiments from synced Instagram insights.';

    public function handle(EvaluateTenantSocialExperiments $experiments): int
    {
        $tenant = $this->option('tenant');
        $result = $experiments->evaluateAll(
            $tenant !== null ? (int) $tenant : null,
        );

        $this->info(sprintf(
            'Evaluated %d experiment(s): %d completed, %d still running.',
            $result['evaluated'],
            $result['completed'],
            $result['running'],
        ));

        return self::SUCCESS;
    }
}
