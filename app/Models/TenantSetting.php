<?php
declare(strict_types=1);
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class TenantSetting extends Model
{
    public const AGENT_KEYS = [
        'learning',
        'revenue_intelligence',
        'director',
        'campaign_planner',
        'creator',
        'critic',
        'calendar',
        'visual_creator',
        'visual_critic',
        'trend_intelligence',
        'market_intelligence',
        'paid_growth',
        'ad_director',
        'reel_intelligence',
        'experiments',
        'conversation_intelligence',
        'reply_drafts',
        'approval_gate',
        'publisher',
    ];
    protected $fillable = [
        'tenant_id', 'autopilot_enabled', 'publishing_enabled',
        'allow_ai_images', 'allow_ai_story_images', 'story_visual_mode',
        'critic_auto_mode', 'critic_approval_threshold', 'critic_max_revisions',
        'trend_auto_refresh', 'trend_refresh_interval_hours',
        'trend_last_attempted_at', 'trend_last_refreshed_at',
        'trend_last_refresh_status', 'trend_last_refresh_error',
        'market_auto_refresh', 'market_refresh_interval_hours',
        'market_country', 'market_region', 'market_city',
        'market_last_attempted_at', 'market_last_refreshed_at',
        'market_last_refresh_status', 'market_last_refresh_error',
        'website_auto_sync', 'website_sync_interval_hours',
        'website_last_attempted_at', 'website_last_synced_at',
        'website_last_sync_status', 'website_last_sync_error',
        'conversation_intelligence_enabled', 'instagram_sales_pipeline_enabled',
        'reply_drafts_enabled', 'reply_sending_enabled',
        'approval_mode', 'default_languages', 'agent_overrides',
    ];

    protected $attributes = [
        'autopilot_enabled' => false,
        'publishing_enabled' => false,
        'allow_ai_images' => true,
        'allow_ai_story_images' => false,
        'story_visual_mode' => 'smart_real_media',
        'critic_auto_mode' => true,
        'critic_approval_threshold' => 85,
        'critic_max_revisions' => 1,
        'trend_auto_refresh' => true,
        'trend_refresh_interval_hours' => 12,
        'market_auto_refresh' => false,
        'market_refresh_interval_hours' => 24,
        'website_auto_sync' => true,
        'website_sync_interval_hours' => 24,
        'conversation_intelligence_enabled' => true,
        'instagram_sales_pipeline_enabled' => true,
        'reply_drafts_enabled' => true,
        'reply_sending_enabled' => false,
        'approval_mode' => 'approval_required',
    ];

    protected function casts(): array
    {
        return [
            'autopilot_enabled' => 'boolean',
            'publishing_enabled' => 'boolean',
            'allow_ai_images' => 'boolean',
            'allow_ai_story_images' => 'boolean',
            'critic_auto_mode' => 'boolean',
            'critic_approval_threshold' => 'integer',
            'critic_max_revisions' => 'integer',
            'trend_auto_refresh' => 'boolean',
            'trend_refresh_interval_hours' => 'integer',
            'trend_last_attempted_at' => 'immutable_datetime',
            'trend_last_refreshed_at' => 'immutable_datetime',
            'market_auto_refresh' => 'boolean',
            'market_refresh_interval_hours' => 'integer',
            'market_last_attempted_at' => 'immutable_datetime',
            'market_last_refreshed_at' => 'immutable_datetime',
            'website_auto_sync' => 'boolean',
            'website_sync_interval_hours' => 'integer',
            'website_last_attempted_at' => 'immutable_datetime',
            'website_last_synced_at' => 'immutable_datetime',
            'conversation_intelligence_enabled' => 'boolean',
            'instagram_sales_pipeline_enabled' => 'boolean',
            'reply_drafts_enabled' => 'boolean',
            'reply_sending_enabled' => 'boolean',
            'default_languages' => 'array',
            'agent_overrides' => 'array',
        ];
    }

    public function agentEnabled(string $agent, bool $default = true): bool
    {
        if (! in_array($agent, self::AGENT_KEYS, true)) {
            return $default;
        }

        $overrides = is_array($this->agent_overrides)
            ? $this->agent_overrides
            : [];

        if (! $default) {
            return false;
        }

        return ! array_key_exists($agent, $overrides)
            || $overrides[$agent] === true;
    }

    public function tenant(): BelongsTo { return $this->belongsTo(Tenant::class); }
}
