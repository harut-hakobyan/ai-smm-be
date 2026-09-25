<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SmmDirectorRun;
use App\Models\SocialAgentDecision;
use App\Models\SocialAudienceSignal;
use App\Models\SocialContentFingerprint;
use App\Models\SocialContentGenerationRun;
use App\Models\SocialContentReview;
use App\Models\SocialConversationSignal;
use App\Models\SocialInboundEvent;
use App\Models\SocialLearningPattern;
use App\Models\SocialPublication;
use App\Models\SocialVisualAsset;
use App\Models\SocialVisualGenerationRun;
use App\Models\Tenant;

final class BuildTenantAgentHealth
{
    /** @return array<string,mixed> */
    public function build(Tenant $tenant, int $days = 30): array
    {
        $days = max(1, min(90, $days));
        $since = now()->subDays($days);

        $decisions = SocialAgentDecision::query()
            ->where('tenant_id', $tenant->id)
            ->where('created_at', '>=', $since)
            ->latest('id')
            ->limit(120)
            ->get();

        $directorRuns = SmmDirectorRun::query()
            ->where('tenant_id', $tenant->id)
            ->where('created_at', '>=', $since)
            ->get();

        $generationRuns = SocialContentGenerationRun::query()
            ->where('tenant_id', $tenant->id)
            ->where('created_at', '>=', $since)
            ->get();

        $reviews = SocialContentReview::query()
            ->where('tenant_id', $tenant->id)
            ->where('created_at', '>=', $since)
            ->get();

        $visualRuns = SocialVisualGenerationRun::query()
            ->where('tenant_id', $tenant->id)
            ->where('created_at', '>=', $since)
            ->get();

        $visuals = SocialVisualAsset::query()
            ->where('tenant_id', $tenant->id)
            ->where('created_at', '>=', $since)
            ->get();

        $publications = SocialPublication::query()
            ->where('tenant_id', $tenant->id)
            ->where('created_at', '>=', $since)
            ->get();

        $inbound = SocialInboundEvent::query()
            ->where('tenant_id', $tenant->id)
            ->where('created_at', '>=', $since)
            ->get();

        $conversationSignals = SocialConversationSignal::query()
            ->where('tenant_id', $tenant->id)
            ->where('created_at', '>=', $since)
            ->count();

        $learningPatterns = SocialLearningPattern::query()
            ->where('tenant_id', $tenant->id)
            ->where('platform', 'instagram')
            ->count();

        $audienceSignals = SocialAudienceSignal::query()
            ->where('tenant_id', $tenant->id)
            ->count();

        $fingerprints = SocialContentFingerprint::query()
            ->where('tenant_id', $tenant->id)
            ->count();

        $agents = [
            $this->director($directorRuns),
            $this->research($learningPatterns, $audienceSignals, $conversationSignals, $fingerprints),
            $this->content($generationRuns, $reviews, $decisions),
            $this->visual($visualRuns, $visuals),
            $this->conversation($inbound, $conversationSignals),
            $this->publisher($publications),
        ];

        return [
            'generated_at' => now()->toIso8601String(),
            'window_days' => $days,
            'agents' => $agents,
            'rules' => [
                'purpose' => 'Operational health and evidence readiness for the tenant SMM system.',
                'no_single_score' => true,
                'director_rule' => 'Treat low-data agents as learning, not failing. Never override publishing or approval safeguards.',
            ],
        ];
    }

    private function director($runs): array
    {
        $completed = $runs->where('status', 'completed')->count();
        $failed = $runs->where('status', 'failed')->count();
        $status = $failed > 0 && $failed >= $completed ? 'watch' : ($completed > 0 ? 'healthy' : 'learning');

        return $this->agent(
            'director',
            'SMM Director',
            $status,
            $status === 'healthy'
                ? 'Director has recent successful strategy runs.'
                : ($status === 'watch' ? 'Director failures deserve inspection.' : 'Director is waiting for more strategy history.'),
            [
                'completed_runs' => $completed,
                'failed_runs' => $failed,
            ],
        );
    }

    private function research(
        int $learningPatterns,
        int $audienceSignals,
        int $conversationSignals,
        int $fingerprints,
    ): array {
        $evidence = $learningPatterns + $audienceSignals + $conversationSignals + $fingerprints;

        return $this->agent(
            'research_intelligence',
            'Research & Learning',
            $evidence > 0 ? 'healthy' : 'learning',
            $evidence > 0
                ? 'Performance, audience, conversation or fatigue evidence is available.'
                : 'Research intelligence is still collecting its first evidence.',
            [
                'performance_patterns' => $learningPatterns,
                'audience_signals' => $audienceSignals,
                'conversation_signals' => $conversationSignals,
                'content_fingerprints' => $fingerprints,
            ],
        );
    }

    private function content($runs, $reviews, $decisions): array
    {
        $failed = $runs->where('status', 'failed')->count();
        $completed = $runs->where('status', 'completed')->count();
        $average = $reviews->isEmpty() ? null : round((float) $reviews->avg('score'), 1);
        $fatigueHeld = $decisions
            ->where('decision_type', 'fatigue_check')
            ->where('outcome', 'held_for_revision')
            ->count();

        $status = $failed > 0 && $failed >= max(1, $completed)
            ? 'watch'
            : ($reviews->isNotEmpty() ? 'healthy' : 'learning');

        return $this->agent(
            'content_creator_critic',
            'Creator & Critic',
            $status,
            $status === 'watch'
                ? 'Recent content generation failures deserve inspection.'
                : ($reviews->isNotEmpty()
                    ? 'Creator/Critic is producing reviewed content.'
                    : 'Creator/Critic is waiting for reviewed content history.'),
            [
                'completed_generation_runs' => $completed,
                'failed_generation_runs' => $failed,
                'reviews' => $reviews->count(),
                'average_quality_score' => $average,
                'fatigue_holds' => $fatigueHeld,
            ],
        );
    }

    private function visual($runs, $assets): array
    {
        $failed = $runs->where('status', 'failed')->count();
        $completed = $runs->where('status', 'completed')->count();
        $approved = $assets->where('status', 'approved')->count();

        $status = $failed > 0 && $failed >= max(1, $completed)
            ? 'watch'
            : ($assets->isNotEmpty() ? 'healthy' : 'learning');

        return $this->agent(
            'visual_creator_critic',
            'Visual Creator & Critic',
            $status,
            $status === 'watch'
                ? 'Recent visual generation failures deserve inspection.'
                : ($assets->isNotEmpty() ? 'Visual generation and review history is available.' : 'Visual intelligence is still learning.'),
            [
                'completed_visual_runs' => $completed,
                'failed_visual_runs' => $failed,
                'visual_assets' => $assets->count(),
                'approved_visuals' => $approved,
            ],
        );
    }

    private function conversation($inbound, int $signals): array
    {
        $failed = $inbound->where('processing_status', 'failed')->count();
        $processed = $inbound->where('processing_status', 'processed')->count();

        $status = $failed > 0 && $failed >= max(1, $processed)
            ? 'watch'
            : ($processed > 0 ? 'healthy' : 'learning');

        return $this->agent(
            'conversation_intelligence',
            'Conversation Intelligence',
            $status,
            $status === 'watch'
                ? 'Inbound classification failures deserve inspection.'
                : ($processed > 0 ? 'Customer conversation signals are being processed.' : 'Conversation intelligence has limited history.'),
            [
                'processed_inbound' => $processed,
                'failed_inbound' => $failed,
                'conversation_signals' => $signals,
            ],
        );
    }

    private function publisher($publications): array
    {
        $published = $publications->where('status', 'published')->count();
        $failed = $publications->where('status', 'failed')->count();
        $uncertain = $publications
            ->whereIn('status', ['reconcile_required', 'reconcile_manual'])
            ->count();

        $status = ($failed + $uncertain) > 0
            ? 'needs_attention'
            : ($published > 0 ? 'healthy' : 'learning');

        return $this->agent(
            'publisher',
            'Publisher',
            $status,
            $status === 'needs_attention'
                ? 'One or more publication states require review.'
                : ($published > 0 ? 'Recent approved content has published successfully.' : 'Publisher has little or no completed history.'),
            [
                'published' => $published,
                'failed' => $failed,
                'reconcile_required' => $uncertain,
            ],
        );
    }

    /** @param array<string,int|float|null> $metrics */
    private function agent(
        string $id,
        string $name,
        string $status,
        string $summary,
        array $metrics,
    ): array {
        return compact('id', 'name', 'status', 'summary', 'metrics');
    }
}
