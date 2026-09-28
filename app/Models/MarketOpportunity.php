<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

final class MarketOpportunity extends Model
{
    protected $fillable = [
        'tenant_id', 'market_intelligence_run_id', 'uuid', 'status',
        'opportunity_type', 'product_key', 'product_name', 'commercial_goal',
        'demand_score', 'competition_score', 'product_fit_score',
        'timing_score', 'opportunity_score', 'confidence',
        'audience_hypothesis', 'offer_hypothesis', 'creative_hypothesis',
        'recommended_action', 'evidence', 'constraints', 'valid_until',
        'acted_at',
    ];

    protected static function booted(): void
    {
        self::creating(static function (MarketOpportunity $opportunity): void {
            $opportunity->uuid ??= (string) Str::uuid();
        });
    }

    protected function casts(): array
    {
        return [
            'demand_score' => 'float',
            'competition_score' => 'float',
            'product_fit_score' => 'float',
            'timing_score' => 'float',
            'opportunity_score' => 'float',
            'confidence' => 'float',
            'evidence' => 'array',
            'constraints' => 'array',
            'valid_until' => 'immutable_datetime',
            'acted_at' => 'immutable_datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(MarketIntelligenceRun::class, 'market_intelligence_run_id');
    }
}
