<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

final class PaidGrowthRun extends Model
{
    protected $fillable = [
        'tenant_id',
        'social_revenue_intelligence_run_id',
        'market_intelligence_run_id',
        'uuid',
        'status',
        'trigger',
        'request',
        'context_snapshot',
        'result',
        'error',
        'started_at',
        'completed_at',
    ];

    protected static function booted(): void
    {
        self::creating(static function (PaidGrowthRun $run): void {
            $run->uuid ??= (string) Str::uuid();
        });
    }

    protected function casts(): array
    {
        return [
            'request' => 'array',
            'context_snapshot' => 'array',
            'result' => 'array',
            'started_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function revenueRun(): BelongsTo
    {
        return $this->belongsTo(
            SocialRevenueIntelligenceRun::class,
            'social_revenue_intelligence_run_id',
        );
    }

    public function marketRun(): BelongsTo
    {
        return $this->belongsTo(
            MarketIntelligenceRun::class,
            'market_intelligence_run_id',
        );
    }

    public function plan(): HasOne
    {
        return $this->hasOne(PaidGrowthPlan::class);
    }
}
