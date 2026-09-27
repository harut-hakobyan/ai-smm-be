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
        'sequence',
        'revenue_opportunity_id',
        'commercial_goal',
        'primary_kpi',
        'offer_angle',
        'content_role',
        'funnel_stage',
        'preferred_format',
        'language',
        'content_pillar',
        'angle',
        'hook_direction',
        'rationale',
        'evidence',
        'used_at',
    ];

    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'evidence' => 'array',
            'used_at' => 'immutable_datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(SocialCampaignPlan::class, 'social_campaign_plan_id');
    }
}
