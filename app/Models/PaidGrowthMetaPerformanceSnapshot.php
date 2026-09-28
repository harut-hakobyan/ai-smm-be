<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class PaidGrowthMetaPerformanceSnapshot extends Model
{
    protected $fillable = [
        'tenant_id',
        'paid_growth_meta_execution_id',
        'campaign_status',
        'campaign_effective_status',
        'adset_status',
        'adset_effective_status',
        'ad_status',
        'ad_effective_status',
        'account_currency',
        'spend',
        'impressions',
        'clicks',
        'reach',
        'frequency',
        'actions',
        'action_values',
        'derived_metrics',
        'raw_insights',
        'insights_error',
        'observed_at',
    ];

    protected function casts(): array
    {
        return [
            'spend' => 'decimal:4',
            'impressions' => 'integer',
            'clicks' => 'integer',
            'reach' => 'integer',
            'frequency' => 'float',
            'actions' => 'array',
            'action_values' => 'array',
            'derived_metrics' => 'array',
            'raw_insights' => 'array',
            'observed_at' => 'immutable_datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function execution(): BelongsTo
    {
        return $this->belongsTo(
            PaidGrowthMetaExecution::class,
            'paid_growth_meta_execution_id',
        );
    }
}
