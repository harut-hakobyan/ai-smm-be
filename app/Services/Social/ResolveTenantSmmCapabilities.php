<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialSourceAsset;
use App\Models\Tenant;

final class ResolveTenantSmmCapabilities
{
    /** @return array<string,mixed> */
    public function resolve(Tenant $tenant): array
    {
        $settings = $tenant->settings()->firstOrCreate(
            ['tenant_id' => $tenant->id],
            [],
        );

        $openAiConfigured = filled(config('social.openai.api_key'));

        $reelSourceCandidates = SocialSourceAsset::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'active')
            ->where('ai_enabled', true)
            ->where('asset_type', 'video')
            ->whereNotNull('duration_ms')
            ->where('duration_ms', '>=', 5000)
            ->get();

        $usableReelSources = $reelSourceCandidates
            ->filter(static function (SocialSourceAsset $asset): bool {
                $metadata = is_array($asset->metadata) ? $asset->metadata : [];

                $profile = is_array($metadata['video_profile'] ?? null)
                    ? $metadata['video_profile']
                    : null;

                return is_array($profile)
                    && (int) ($profile['profile_version'] ?? 1) >= AnalyzeTenantSourceVideo::PROFILE_VERSION;
            })
            ->count();

        $latestReelAnalysisError = $reelSourceCandidates
            ->map(static function (SocialSourceAsset $asset): ?array {
                $metadata = is_array($asset->metadata) ? $asset->metadata : [];
                $error = $metadata['video_analysis_error'] ?? null;

                return is_array($error) ? $error : null;
            })
            ->filter()
            ->sortByDesc(static fn (array $error): string => (string) ($error['failed_at'] ?? ''))
            ->first();

        $reelBlockCode = null;
        $reelBlockReason = null;

        if ($usableReelSources === 0) {
            if (($latestReelAnalysisError['code'] ?? null) === 'openai_credits_exhausted') {
                $reelBlockCode = 'openai_credits_exhausted';
                $reelBlockReason = 'OpenAI API credits are exhausted. Reel source analysis cannot complete.';
            } elseif ($reelSourceCandidates->isEmpty()) {
                $reelBlockCode = 'no_eligible_source_video';
                $reelBlockReason = 'No active AI-enabled source video of at least 5 seconds is available.';
            } else {
                $reelBlockCode = 'no_analyzed_source_video';
                $reelBlockReason = 'Eligible source videos exist, but none has completed the required Reel analysis yet.';
            }
        }

        $autopilotEnabled = $settings->autopilot_enabled === true;
        $approvalMode = (string) ($settings->approval_mode ?: 'approval_required');

        $mode = match (true) {
            ! $autopilotEnabled => 'manual',
            $approvalMode === 'draft' => 'draft',
            $approvalMode === 'auto_publish' => 'autopilot',
            default => 'approval',
        };

        $connection = $tenant->socialConnections()
            ->where('platform', 'instagram')
            ->where('status', 'active')
            ->latest('id')
            ->first();

        $instagramConnected = $connection !== null;
        $instagramTokenPresent = $connection !== null
            && is_string($connection->access_token)
            && trim((string) $connection->access_token) !== '';
        $instagramTokenValid = $connection !== null
            && (! $connection->token_expires_at
                || $connection->token_expires_at->isFuture());
        $publishScopeGranted = $connection !== null
            && in_array(
                'instagram_business_content_publish',
                $connection->scopes ?? [],
                true,
            );
        $insightsScopeGranted = $connection !== null
            && in_array(
                'instagram_business_manage_insights',
                $connection->scopes ?? [],
                true,
            );
        $instagramSyncReady = $instagramConnected
            && $instagramTokenPresent
            && $instagramTokenValid;
        $instagramInsightsReady = $instagramSyncReady
            && $insightsScopeGranted;

        $globalPublishing = config('social.publish_enabled') === true;
        $tenantPublishing = $settings->publishing_enabled === true;
        $agentEnabled = static fn (string $agent, bool $available = true): bool =>
            $settings->agentEnabled($agent, $available);

        $stages = [
            'instagram_sync' => $instagramSyncReady,
            'instagram_insights' => $instagramInsightsReady,
            'learning' => $agentEnabled('learning'),
            'revenue_intelligence' => $agentEnabled(
                'revenue_intelligence',
                $openAiConfigured
                    && config('social.openai.revenue.enabled') === true,
            ),
            'director' => $agentEnabled(
                'director',
                $openAiConfigured
                    && config('social.openai.director.enabled') === true,
            ),
            'campaign_planner' => $agentEnabled(
                'campaign_planner',
                $openAiConfigured
                    && config('social.openai.campaign.enabled') === true,
            ),
            'creator' => $agentEnabled(
                'creator',
                $openAiConfigured
                    && config('social.openai.creator.enabled') === true,
            ),
            'critic' => $agentEnabled(
                'critic',
                $openAiConfigured
                    && config('social.openai.critic.enabled') === true,
            ),
            'calendar' => $agentEnabled('calendar'),
            'visual_creator' => $agentEnabled(
                'visual_creator',
                $openAiConfigured
                    && config('social.openai.visual.enabled') === true,
            ),
            'visual_critic' => $agentEnabled(
                'visual_critic',
                $openAiConfigured
                    && config('social.openai.visual.enabled') === true,
            ),
            'trend_intelligence' => $agentEnabled(
                'trend_intelligence',
                $openAiConfigured
                    && config('social.openai.trends.enabled') === true,
            ),
            'market_intelligence' => $agentEnabled(
                'market_intelligence',
                $openAiConfigured
                    && config('social.openai.market.enabled') === true,
            ),
            'paid_growth' => $agentEnabled(
                'paid_growth',
                $openAiConfigured
                    && config('social.openai.paid_growth.enabled') === true,
            ),
            'reel_intelligence' => $agentEnabled(
                'reel_intelligence',
                $openAiConfigured
                    && config('social.openai.reels.intelligence_enabled') === true,
            ),
            'experiments' => $agentEnabled(
                'experiments',
                $openAiConfigured
                    && config('social.openai.experiments.enabled') === true,
            ),
            'conversation_intelligence' => $agentEnabled(
                'conversation_intelligence',
                $settings->conversation_intelligence_enabled === true,
            ),
            'reply_drafts' => $agentEnabled(
                'reply_drafts',
                $settings->reply_drafts_enabled === true
                    && $settings->conversation_intelligence_enabled === true,
            ),
            'reply_sending' => config('social.reply_send_enabled') === true
                && $settings->reply_sending_enabled === true,
            'approval_gate' => $agentEnabled(
                'approval_gate',
                in_array($mode, ['approval', 'autopilot'], true),
            ),
            'publisher' => false,
        ];
        $stages['ad_director'] = $agentEnabled(
            'ad_director',
            ($stages['paid_growth'] ?? false) === true,
        );

        $publisherAvailable = $globalPublishing
            && $tenantPublishing
            && $instagramSyncReady
            && $publishScopeGranted;
        $stages['publisher'] = $agentEnabled('publisher', $publisherAvailable);

        $approvedPublishingAllowed = $publisherAvailable
            && $stages['publisher'] === true;

        $requiredAutopilotStages = [
            'instagram_sync',
            'revenue_intelligence',
            'director',
            'creator',
            'critic',
            'calendar',
            'visual_creator',
            'visual_critic',
        ];

        if (in_array($mode, ['approval', 'autopilot'], true)) {
            $requiredAutopilotStages[] = 'approval_gate';
        }

        $missingAutopilotStages = collect($requiredAutopilotStages)
            ->reject(static fn (string $stage): bool =>
                ($stages[$stage] ?? false) === true
            )
            ->values()
            ->all();

        return [
            'mode' => $mode,
            'autopilot_enabled' => $autopilotEnabled,
            'approval_mode' => $approvalMode,
            'human_approval_required' => $mode === 'approval'
                && ($stages['approval_gate'] ?? false) === true,
            'automatic_approval_allowed' => $mode === 'autopilot'
                && ($stages['approval_gate'] ?? false) === true,
            'approved_publishing_allowed' => $approvedPublishingAllowed,
            'automatic_publishing_allowed' => $mode === 'autopilot'
                && ($stages['approval_gate'] ?? false) === true
                && $approvedPublishingAllowed,
            'global_publishing_enabled' => $globalPublishing,
            'tenant_publishing_enabled' => $tenantPublishing,
            'openai_configured' => $openAiConfigured,
            'content_generation' => [
                'photo_generation_available' => true,
                'story_generation_available' => true,
                'story_video_generation_available' => $usableReelSources > 0,
                'reel_generation_available' => $usableReelSources > 0,
                'usable_reel_sources' => $usableReelSources,
                'reel_block_code' => $reelBlockCode,
                'reel_block_reason' => $reelBlockReason,
                'carousel_generation_available' => true,
                'generatable_content_types' => $usableReelSources > 0
                    ? ['photo', 'carousel', 'story', 'story_video', 'reel']
                    : ['photo', 'carousel', 'story'],
            ],
            'instagram' => [
                'connected' => $instagramConnected,
                'username' => $connection?->username,
                'token_present' => $instagramTokenPresent,
                'token_valid' => $instagramTokenValid,
                'publish_scope_granted' => $publishScopeGranted,
                'insights_scope_granted' => $insightsScopeGranted,
                'insights_ready' => $instagramInsightsReady,
                'sync_ready' => $instagramSyncReady,
            ],
            'stages' => $stages,
            'agent_controls' => [
                'available' => \App\Models\TenantSetting::AGENT_KEYS,
                'overrides' => is_array($settings->agent_overrides)
                    ? $settings->agent_overrides
                    : [],
            ],
            'autopilot_ready' => $autopilotEnabled
                && $missingAutopilotStages === [],
            'required_autopilot_stages' => $requiredAutopilotStages,
            'missing_autopilot_stages' => $missingAutopilotStages,
            'stop_after' => match ($mode) {
                'draft' => 'visual_review',
                'approval' => 'human_approval',
                'autopilot' => 'publish',
                default => 'manual',
            },
            'safety' => [
                'publishing_kill_switch_overrides_mode' => true,
                'reply_kill_switch_overrides_mode' => true,
                'version_locked_approval_required_for_publish' => true,
                'tenant_isolation_required' => true,
            ],
        ];
    }
}
