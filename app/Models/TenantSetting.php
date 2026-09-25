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
            'default_languages' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
