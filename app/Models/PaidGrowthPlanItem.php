<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class PaidGrowthPlanItem extends Model
{
    protected $fillable = [
        'tenant_id',
        'paid_growth_plan_id',
        'sequence',
        'market_opportunity_uuid',
        'revenue_opportunity_id',
        'product_key',
        'product_name',
        'commercial_goal',
        'primary_kpi',
        'audience_type',
        'audience_hypothesis',
        'audience_constraints',
        'creative_asset_ids',
        'creative_direction',
        'destination',
        'optimization_goal',
        'suggested_daily_budget',
        'budget_share_percent',
        'priority_score',
        'confidence',
        'readiness',
        'evidence',
        'assumptions',
        'safety_constraints',
    ];

    protected function casts(): array
    {
        return [
            'audience_constraints' => 'array',
            'creative_asset_ids' => 'array',
            'suggested_daily_budget' => 'decimal:2',
            'budget_share_percent' => 'float',
            'priority_score' => 'float',
            'confidence' => 'float',
            'evidence' => 'array',
            'assumptions' => 'array',
            'safety_constraints' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(PaidGrowthPlan::class, 'paid_growth_plan_id');
    }
}
