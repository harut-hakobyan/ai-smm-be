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

        $usableReelSources = SocialSourceAsset::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'active')
            ->where('ai_enabled', true)
            ->where('asset_type', 'video')
            ->whereNotNull('duration_ms')
            ->where('duration_ms', '>=', 5000)
            ->get()
            ->filter(static function (SocialSourceAsset $asset): bool {
                $metadata = is_array($asset->metadata) ? $asset->metadata : [];

                $profile = is_array($metadata['video_profile'] ?? null)
                    ? $metadata['video_profile']
                    : null;

                return is_array($profile)
                    && (int) ($profile['profile_version'] ?? 1) >= AnalyzeTenantSourceVideo::PROFILE_VERSION;
            })
            ->count();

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
        $approvedPublishingAllowed = $globalPublishing
            && $tenantPublishing
            && $instagramSyncReady
            && $publishScopeGranted;

        $stages = [
                'instagram_sync' => $instagramSyncReady,
                'instagram_insights' => $instagramInsightsReady,
                'learning' => true,
                'director' => $openAiConfigured
                    && config('social.openai.director.enabled') === true,
                'campaign_planner' => $openAiConfigured
                    && config('social.openai.campaign.enabled') === true,
                'creator' => $openAiConfigured
                    && config('social.openai.creator.enabled') === true,
                'critic' => $openAiConfigured
                    && config('social.openai.critic.enabled') === true,
                'calendar' => true,
                'visual_creator' => $openAiConfigured
                    && config('social.openai.visual.enabled') === true,
                'visual_critic' => $openAiConfigured
                    && config('social.openai.visual.enabled') === true,
                'trend_intelligence' => $openAiConfigured
                    && config('social.openai.trends.enabled') === true,
                'reel_intelligence' => $openAiConfigured
                    && config('social.openai.reels.intelligence_enabled') === true,
                'experiments' => $openAiConfigured
                    && config('social.openai.experiments.enabled') === true,
                'conversation_intelligence' =>
                    $settings->conversation_intelligence_enabled === true,
                'reply_drafts' => $settings->reply_drafts_enabled === true,
                'reply_sending' => config('social.reply_send_enabled') === true
                    && $settings->reply_sending_enabled === true,
                'approval_gate' => in_array($mode, ['approval', 'autopilot'], true),
                'publisher' => $approvedPublishingAllowed,
        ];

        $requiredAutopilotStages = [
            'instagram_sync',
            'director',
            'creator',
            'critic',
            'visual_creator',
            'visual_critic',
        ];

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
            'human_approval_required' => $mode === 'approval',
            'automatic_approval_allowed' => $mode === 'autopilot',
            'approved_publishing_allowed' => $approvedPublishingAllowed,
            'automatic_publishing_allowed' => $mode === 'autopilot'
                && $approvedPublishingAllowed,
            'global_publishing_enabled' => $globalPublishing,
            'tenant_publishing_enabled' => $tenantPublishing,
            'openai_configured' => $openAiConfigured,
            'content_generation' => [
                'photo_generation_available' => true,
                'reel_generation_available' => $usableReelSources > 0,
                'usable_reel_sources' => $usableReelSources,
                'carousel_generation_available' => true,
                'generatable_content_types' => $usableReelSources > 0
                    ? ['photo', 'carousel', 'reel']
                    : ['photo', 'carousel'],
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
