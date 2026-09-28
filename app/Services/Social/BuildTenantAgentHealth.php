<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\MarketIntelligenceRun;
use App\Models\PaidGrowthRun;
use App\Models\SmmDirectorRun;
use App\Models\SocialContentGenerationRun;
use App\Models\SocialContentReview;
use App\Models\SocialConversationSignal;
use App\Models\SocialPublication;
use App\Models\SocialVisualGenerationRun;
use App\Models\SocialVisualReview;
use App\Models\Tenant;

final class BuildTenantAgentHealth
{
    /** @return array<string,mixed> */
    public function build(Tenant $tenant, int $days = 30): array
    {
        $days = max(1, min(90, $days));
        $since = now()->subDays($days);

        $marketRuns = MarketIntelligenceRun::query()->where('tenant_id', $tenant->id)->where('created_at', '>=', $since)->get();
        $paidGrowthRuns = PaidGrowthRun::query()->where('tenant_id', $tenant->id)->where('created_at', '>=', $since)->get();
        $directorRuns = SmmDirectorRun::query()->where('tenant_id', $tenant->id)->where('created_at', '>=', $since)->get();
        $generationRuns = SocialContentGenerationRun::query()->where('tenant_id', $tenant->id)->where('created_at', '>=', $since)->get();
        $visualRuns = SocialVisualGenerationRun::query()->where('tenant_id', $tenant->id)->where('created_at', '>=', $since)->get();
        $reviews = SocialContentReview::query()->where('tenant_id', $tenant->id)->where('created_at', '>=', $since)->get();
        $visualReviews = SocialVisualReview::query()->where('tenant_id', $tenant->id)->where('created_at', '>=', $since)->get();
        $publications = SocialPublication::query()->where('tenant_id', $tenant->id)->where('created_at', '>=', $since)->get();
        $conversationSignals = SocialConversationSignal::query()->where('tenant_id', $tenant->id)->where('created_at', '>=', $since)->count();

        return [
            'window_days' => $days,
            'agents' => [
                $this->runAgent(
                    'market_intelligence',
                    'Market Intelligence',
                    $marketRuns->count(),
                    $marketRuns->where('status', 'failed')->count(),
                    [
                        'completed' => $marketRuns->where('status', 'completed')->count(),
                        'sources' => (int) $marketRuns->sum('sources_count'),
                        'signals' => (int) $marketRuns->sum('signals_count'),
                        'opportunities' => (int) $marketRuns->sum('opportunities_count'),
                    ],
                ),
                $this->runAgent(
                    'paid_growth',
                    'Paid Growth',
                    $paidGrowthRuns->count(),
                    $paidGrowthRuns->where('status', 'failed')->count(),
                    [
                        'completed' => $paidGrowthRuns->where('status', 'completed')->count(),
                        'planning_only' => true,
                        'real_money_execution_allowed' => false,
                    ],
                ),
                $this->runAgent('director', 'SMM Director', $directorRuns->count(), $directorRuns->where('status', 'failed')->count()),
                $this->runAgent('creator_critic', 'Creator + Critic', $generationRuns->count(), $generationRuns->where('status', 'failed')->count(), [
                    'reviews' => $reviews->count(),
                    'approved' => $reviews->where('status', 'approved')->count(),
                    'average_score' => $reviews->avg('score') !== null ? round((float) $reviews->avg('score'), 1) : null,
                ]),
                $this->runAgent('visual', 'Visual Creator + Critic', $visualRuns->count(), $visualRuns->where('status', 'failed')->count(), [
                    'reviews' => $visualReviews->count(),
                    'approved' => $visualReviews->where('status', 'approved')->count(),
                    'average_score' => $visualReviews->avg('score') !== null ? round((float) $visualReviews->avg('score'), 1) : null,
                ]),
                [
                    'id' => 'conversation',
                    'name' => 'Conversation Intelligence',
                    'status' => $conversationSignals > 0 ? 'healthy' : 'learning',
                    'metrics' => ['signals' => $conversationSignals],
                ],
                [
                    'id' => 'publisher',
                    'name' => 'Publisher',
                    'status' => $publications->whereIn('status', ['failed', 'reconcile_manual'])->isNotEmpty()
                        ? 'needs_attention'
                        : ($publications->where('status', 'published')->isNotEmpty() ? 'healthy' : 'learning'),
                    'metrics' => [
                        'published' => $publications->where('status', 'published')->count(),
                        'failed' => $publications->where('status', 'failed')->count(),
                        'reconcile_manual' => $publications->where('status', 'reconcile_manual')->count(),
                    ],
                ],
            ],
            'rules' => [
                'director_use' => 'Operational diagnostic evidence only; low activity is not automatically a failure.',
            ],
        ];
    }

    /** @param array<string,mixed> $extra */
    private function runAgent(string $id, string $name, int $runs, int $failed, array $extra = []): array
    {
        $status = $runs === 0 ? 'learning' : ($failed > 0 && ($failed / max(1, $runs)) >= 0.5 ? 'watch' : 'healthy');

        return [
            'id' => $id,
            'name' => $name,
            'status' => $status,
            'metrics' => ['runs' => $runs, 'failed' => $failed, ...$extra],
        ];
    }
}
