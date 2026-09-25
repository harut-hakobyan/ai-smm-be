<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class SocialCampaignItem extends Model
{
    protected $fillable = [
        'tenant_id',
        'social_campaign_plan_id',
        'recommendation_index',
        'sequence',
        'status',
        'content_role',
        'theme',
        'angle_hint',
        'preferred_kind',
        'language',
        'funnel_stage',
        'audience_intent',
        'content_intent',
        'seasonal_connection',
        'trend_signal_id',
        'rationale',
        'used_at',
    ];

    protected function casts(): array
    {
        return [
            'recommendation_index' => 'integer',
            'sequence' => 'integer',
            'used_at' => 'immutable_datetime',
        ];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(SocialCampaignPlan::class, 'social_campaign_plan_id');
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function trendSignal(): BelongsTo
    {
        return $this->belongsTo(SocialTrendSignal::class, 'trend_signal_id');
    }
}
