<?php
declare(strict_types=1);
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class TenantSetting extends Model
{
    protected $fillable = [
        'tenant_id',
        'autopilot_enabled',
        'publishing_enabled',
        'conversation_intelligence_enabled',
        'reply_drafts_enabled',
        'reply_sending_enabled',
        'content_fatigue_enabled',
        'fatigue_window_days',
        'fatigue_medium_threshold',
        'fatigue_high_threshold',
        'audience_intelligence_enabled',
        'audience_learning_window_days',
        'agent_health_enabled',
        'seasonality_intelligence_enabled',
        'seasonality_learning_window_days',
        'seasonality_horizon_months',
        'trend_intelligence_enabled',
        'trend_lookback_days',
        'trend_refresh_hours',
        'campaign_planner_enabled',
        'campaign_horizon_weeks',
        'campaign_replan_days',
        'approval_mode',
        'default_languages',
    ];

    protected $attributes = [
        'autopilot_enabled' => false,
        'publishing_enabled' => false,
        'conversation_intelligence_enabled' => true,
        'reply_drafts_enabled' => true,
        'reply_sending_enabled' => false,
        'content_fatigue_enabled' => true,
        'fatigue_window_days' => 30,
        'fatigue_medium_threshold' => 55,
        'fatigue_high_threshold' => 75,
        'audience_intelligence_enabled' => true,
        'audience_learning_window_days' => 120,
        'agent_health_enabled' => true,
        'seasonality_intelligence_enabled' => true,
        'seasonality_learning_window_days' => 365,
        'seasonality_horizon_months' => 3,
        'trend_intelligence_enabled' => true,
        'trend_lookback_days' => 14,
        'trend_refresh_hours' => 12,
        'campaign_planner_enabled' => true,
        'campaign_horizon_weeks' => 2,
        'campaign_replan_days' => 7,
        'approval_mode' => 'approval_required',
    ];

    protected function casts(): array
    {
        return [
            'autopilot_enabled' => 'boolean',
            'publishing_enabled' => 'boolean',
            'conversation_intelligence_enabled' => 'boolean',
            'reply_drafts_enabled' => 'boolean',
            'reply_sending_enabled' => 'boolean',
            'content_fatigue_enabled' => 'boolean',
            'fatigue_window_days' => 'integer',
            'fatigue_medium_threshold' => 'integer',
            'fatigue_high_threshold' => 'integer',
            'audience_intelligence_enabled' => 'boolean',
            'audience_learning_window_days' => 'integer',
            'agent_health_enabled' => 'boolean',
            'seasonality_intelligence_enabled' => 'boolean',
            'seasonality_learning_window_days' => 'integer',
            'seasonality_horizon_months' => 'integer',
            'trend_intelligence_enabled' => 'boolean',
            'trend_lookback_days' => 'integer',
            'trend_refresh_hours' => 'integer',
            'campaign_planner_enabled' => 'boolean',
            'campaign_horizon_weeks' => 'integer',
            'campaign_replan_days' => 'integer',
            'default_languages' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
