<?php
use App\Http\Controllers\Api\V1\ApprovalQueueController;
use App\Http\Controllers\Api\V1\AgentCommandCenterController;
use App\Http\Controllers\Api\V1\AutopilotController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BusinessProfileController;
use App\Http\Controllers\Api\V1\BusinessKnowledgeController;
use App\Http\Controllers\Api\V1\ContentDraftController;
use App\Http\Controllers\Api\V1\DataDeletionRequestController;
use App\Http\Controllers\Api\V1\DirectorAssetRequestController;
use App\Http\Controllers\Api\V1\ConversationIntelligenceController;
use App\Http\Controllers\Api\V1\ConversationReplyController;
use App\Http\Controllers\Api\V1\ContentCalendarController;
use App\Http\Controllers\Api\V1\VisualAssetController;
use App\Http\Controllers\Api\V1\InstagramOAuthController;
use App\Http\Controllers\Api\V1\InstagramPublishAssetController;
use App\Http\Controllers\Api\V1\InstagramSyncController;
use App\Http\Controllers\Api\V1\InstagramWebhookController;
use App\Http\Controllers\Api\V1\ManualContentController;
use App\Http\Controllers\Api\V1\MarketIntelligenceController;
use App\Http\Controllers\Api\V1\MetaAdsConnectionController;
use App\Http\Controllers\Api\V1\MetaAdsAssetController;
use App\Http\Controllers\Api\V1\PaidGrowthController;
use App\Http\Controllers\Api\V1\PaidGrowthAdDraftController;
use App\Http\Controllers\Api\V1\PaidGrowthExecutionPackageController;
use App\Http\Controllers\Api\V1\PaidGrowthMetaExecutionController;
use App\Http\Controllers\Api\V1\ManychatWebhookController;
use App\Http\Controllers\Api\V1\SocialConnectionController;
use App\Http\Controllers\Api\V1\SocialCampaignPlanController;
use App\Http\Controllers\Api\V1\SocialIntelligenceController;
use App\Http\Controllers\Api\V1\SocialSourceAssetController;
use App\Http\Controllers\Api\V1\PublisherController;
use App\Http\Controllers\Api\V1\SmmDirectorController;
use App\Http\Controllers\Api\V1\SalesAttributionController;
use App\Http\Controllers\Api\V1\TenantController;
use App\Http\Controllers\Api\V1\TenantSettingsController;
use App\Http\Controllers\Api\V1\TrendIntelligenceController;
use App\Http\Controllers\Api\V1\WebsiteSyncController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::get('health', static fn () => response()->json([
        'status' => 'ok',
        'service' => 'ai-smm-api',
        'time' => now()->toIso8601String(),
    ]));

    Route::post('data-deletion-requests', [DataDeletionRequestController::class, 'store'])
        ->middleware('throttle:5,1');

    Route::get('integrations/instagram/callback', [InstagramOAuthController::class, 'callback'])
        ->name('instagram.oauth.callback');
    Route::get('integrations/meta-ads/callback', [MetaAdsConnectionController::class, 'callback'])
        ->name('meta-ads.oauth.callback');

    Route::get('publish-assets/{publication}/{asset}', [InstagramPublishAssetController::class, 'show'])
        ->middleware('signed:relative')
        ->name('instagram.publish.asset');

    Route::get('webhooks/instagram', [InstagramWebhookController::class, 'verify'])
        ->name('instagram.webhook.verify');
    Route::post('webhooks/instagram', [InstagramWebhookController::class, 'receive'])
        ->name('instagram.webhook.receive');

    Route::post('webhooks/manychat/{tenant}', [ManychatWebhookController::class, 'receive'])
        ->middleware('throttle:120,1')
        ->name('manychat.webhook.receive');

    Route::prefix('auth')->group(function (): void {
        Route::post('register', [AuthController::class, 'register'])->middleware('throttle:10,1');
        Route::post('login', [AuthController::class, 'login'])->middleware('throttle:10,1');
    });

    Route::middleware('auth:sanctum')->group(function (): void {
        Route::get('me', [AuthController::class, 'me']);
        Route::post('auth/logout', [AuthController::class, 'logout']);

        Route::get('tenants', [TenantController::class, 'index']);
        Route::post('tenants', [TenantController::class, 'store']);

        Route::prefix('tenants/{tenant}')->middleware('tenant')->group(function (): void {
            Route::get('/', [TenantController::class, 'show']);
            Route::get('business-profile', [BusinessProfileController::class, 'show']);
            Route::put('business-profile', [BusinessProfileController::class, 'update']);
            Route::get('business-knowledge', [BusinessKnowledgeController::class, 'index']);
            Route::post('business-knowledge/import-website', [BusinessKnowledgeController::class, 'importWebsite'])
                ->middleware('throttle:3,1');
            Route::post('business-knowledge', [BusinessKnowledgeController::class, 'store']);
            Route::put('business-knowledge/{knowledgeItem}', [BusinessKnowledgeController::class, 'update']);
            Route::delete('business-knowledge/{knowledgeItem}', [BusinessKnowledgeController::class, 'destroy']);
            Route::get('settings', [TenantSettingsController::class, 'show']);
            Route::put('settings', [TenantSettingsController::class, 'update']);
            Route::get('website-sync', [WebsiteSyncController::class, 'show']);
            Route::post('website-sync', [WebsiteSyncController::class, 'sync'])
                ->middleware('throttle:3,1');
            Route::get('trend-intelligence', [TrendIntelligenceController::class, 'show']);
            Route::post('trend-intelligence/refresh', [TrendIntelligenceController::class, 'refresh'])
                ->middleware('throttle:4,1');
            Route::get('market-intelligence', [MarketIntelligenceController::class, 'show']);
            Route::post('market-intelligence/refresh', [MarketIntelligenceController::class, 'refresh'])
                ->middleware('throttle:2,1');
            Route::get('paid-growth', [PaidGrowthController::class, 'show']);
            Route::post('paid-growth/plan', [PaidGrowthController::class, 'plan'])
                ->middleware('throttle:2,1');
            Route::get('paid-growth/ad-drafts', [PaidGrowthAdDraftController::class, 'index']);
            Route::post(
                'paid-growth/items/{planItem}/ad-draft',
                [PaidGrowthAdDraftController::class, 'store'],
            )->middleware('throttle:10,1');
            Route::post(
                'paid-growth/ad-drafts/{draft}/approve',
                [PaidGrowthAdDraftController::class, 'approve'],
            )->middleware('throttle:20,1');
            Route::post(
                'paid-growth/ad-drafts/{draft}/reject',
                [PaidGrowthAdDraftController::class, 'reject'],
            )->middleware('throttle:20,1');
            Route::get(
                'paid-growth/execution-packages',
                [PaidGrowthExecutionPackageController::class, 'index'],
            );
            Route::post(
                'paid-growth/ad-drafts/{draft}/execution-package',
                [PaidGrowthExecutionPackageController::class, 'store'],
            )->middleware('throttle:5,1');
            Route::post(
                'paid-growth/execution-packages/{package}/approve',
                [PaidGrowthExecutionPackageController::class, 'approve'],
            )->middleware('throttle:20,1');
            Route::post(
                'paid-growth/execution-packages/{package}/reject',
                [PaidGrowthExecutionPackageController::class, 'reject'],
            )->middleware('throttle:20,1');
            Route::get(
                'paid-growth/meta-executions',
                [PaidGrowthMetaExecutionController::class, 'index'],
            );
            Route::post(
                'paid-growth/execution-packages/{package}/create-paused-meta',
                [PaidGrowthMetaExecutionController::class, 'store'],
            )->middleware('throttle:2,1');
            Route::post(
                'paid-growth/meta-executions/{execution}/sync',
                [PaidGrowthMetaExecutionController::class, 'sync'],
            )->middleware('throttle:20,1');
            Route::post(
                'paid-growth/meta-executions/{execution}/performance-sync',
                [PaidGrowthMetaExecutionController::class, 'performance'],
            )->middleware('throttle:10,1');
            Route::post(
                'paid-growth/meta-executions/{execution}/activate',
                [PaidGrowthMetaExecutionController::class, 'activate'],
            )->middleware('throttle:2,1');
            Route::post(
                'paid-growth/meta-executions/{execution}/pause',
                [PaidGrowthMetaExecutionController::class, 'pause'],
            )->middleware('throttle:10,1');
            Route::delete(
                'paid-growth/meta-executions/{execution}/remote',
                [PaidGrowthMetaExecutionController::class, 'emergencyDelete'],
            )->middleware('throttle:5,1');

            Route::get('meta-ads', [MetaAdsConnectionController::class, 'show']);
            Route::put('meta-ads/app-config', [MetaAdsConnectionController::class, 'updateAppConfig'])
                ->middleware('throttle:10,1');
            Route::post('meta-ads/connect', [MetaAdsConnectionController::class, 'connect'])
                ->middleware('throttle:5,1');
            Route::post('meta-ads/select-account', [MetaAdsConnectionController::class, 'selectAccount'])
                ->middleware('throttle:10,1');
            Route::post('meta-ads/verify', [MetaAdsConnectionController::class, 'verify'])
                ->middleware('throttle:5,1');
            Route::post('meta-ads/assets/refresh', [MetaAdsAssetController::class, 'refresh'])
                ->middleware('throttle:5,1');
            Route::post('meta-ads/assets/select-page', [MetaAdsAssetController::class, 'selectPage'])
                ->middleware('throttle:10,1');
            Route::post('meta-ads/assets/select-pixel', [MetaAdsAssetController::class, 'selectPixel'])
                ->middleware('throttle:10,1');
            Route::delete('meta-ads', [MetaAdsConnectionController::class, 'destroy']);

            Route::get('agent-command-center', [AgentCommandCenterController::class, 'show']);
            Route::get('autopilot', [AutopilotController::class, 'show']);
            Route::post('autopilot/run', [AutopilotController::class, 'run']);
            Route::post('autopilot/{run}/resume', [AutopilotController::class, 'resume']);
            Route::get('director', [SmmDirectorController::class, 'show']);
            Route::get('intelligence', [SocialIntelligenceController::class, 'show']);
            Route::post('director/run', [SmmDirectorController::class, 'run']);
            Route::get('content-drafts', [ContentDraftController::class, 'index']);
            Route::post('content-drafts/generate', [ContentDraftController::class, 'generate']);
            Route::delete('content-drafts', [ContentDraftController::class, 'destroyAll']);
            Route::delete('content-drafts/{draftGroupUuid}', [ContentDraftController::class, 'destroy']);
            Route::get('manual-content', [ManualContentController::class, 'index']);
            Route::post('manual-content', [ManualContentController::class, 'store']);
            Route::get('manual-content/{generationRun}', [ManualContentController::class, 'show']);
            Route::get('content-campaign', [SocialCampaignPlanController::class, 'show']);
            Route::post('content-campaign/plan', [SocialCampaignPlanController::class, 'plan']);
            Route::get('content-calendar', [ContentCalendarController::class, 'show']);
            Route::post('content-calendar/plan', [ContentCalendarController::class, 'plan']);
            Route::get('source-assets', [SocialSourceAssetController::class, 'index']);
            Route::post('source-assets', [SocialSourceAssetController::class, 'store']);
            Route::patch('source-assets/{sourceAsset}', [SocialSourceAssetController::class, 'update']);
            Route::get('source-assets/{sourceAsset}/file', [SocialSourceAssetController::class, 'file']);
            Route::delete('source-assets/{sourceAsset}', [SocialSourceAssetController::class, 'destroy']);
            Route::post(
                'asset-requests/{assetRequest}/decline',
                [DirectorAssetRequestController::class, 'decline'],
            );
            Route::get('visual-assets', [VisualAssetController::class, 'index']);
            Route::post('visual-assets/generate', [VisualAssetController::class, 'generate']);
            Route::get('visual-assets/{asset}/file', [VisualAssetController::class, 'file']);
            Route::get('approval-queue', [ApprovalQueueController::class, 'index']);
            Route::post('approval-queue/{calendarItem}/approve', [ApprovalQueueController::class, 'approve']);
            Route::post('approval-queue/{calendarItem}/request-changes', [ApprovalQueueController::class, 'requestChanges']);
            Route::post('approval-queue/{calendarItem}/reject', [ApprovalQueueController::class, 'reject']);
            Route::get('publisher', [PublisherController::class, 'index']);
            Route::get('sales-attribution', [SalesAttributionController::class, 'index']);
            Route::post('sales-orders', [SalesAttributionController::class, 'store']);
            Route::patch('sales-orders/{salesOrder}', [SalesAttributionController::class, 'update']);
            Route::post(
                'sales-orders/{salesOrder}/attributions',
                [SalesAttributionController::class, 'addAttribution'],
            );
            Route::get('conversation-intelligence', [ConversationIntelligenceController::class, 'index']);
            Route::post(
                'conversation-intelligence/{inboundEvent}/reply/send',
                [ConversationReplyController::class, 'send'],
            )->middleware('throttle:20,1');
            Route::post('publisher/{publication}/retry', [PublisherController::class, 'retry']);

            Route::get('social-connections', [SocialConnectionController::class, 'index']);
            Route::post('social-connections/instagram/connect', [InstagramOAuthController::class, 'connect']);
            Route::post('social-connections/{connection}/sync', [InstagramSyncController::class, 'sync']);
            Route::get('social-connections/{connection}/media', [InstagramSyncController::class, 'media']);
            Route::get('social-connections/{connection}/performance', [InstagramSyncController::class, 'performance']);
            Route::delete('social-connections/{connection}', [SocialConnectionController::class, 'destroy']);
        });
    });
});
