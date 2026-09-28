<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

final class MarketIntelligenceRun extends Model
{
    protected $fillable = [
        'tenant_id', 'uuid', 'status', 'trigger',
        'market_country', 'market_region', 'market_city',
        'industry', 'category', 'sources_count', 'signals_count',
        'opportunities_count', 'confidence', 'request', 'summary',
        'error', 'started_at', 'completed_at',
    ];

    protected static function booted(): void
    {
        self::creating(static function (MarketIntelligenceRun $run): void {
            $run->uuid ??= (string) Str::uuid();
        });
    }

    protected function casts(): array
    {
        return [
            'sources_count' => 'integer',
            'signals_count' => 'integer',
            'opportunities_count' => 'integer',
            'confidence' => 'float',
            'request' => 'array',
            'summary' => 'array',
            'started_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function sources(): HasMany
    {
        return $this->hasMany(MarketSourceEvidence::class);
    }

    public function signals(): HasMany
    {
        return $this->hasMany(MarketIntelligenceSignal::class);
    }

    public function opportunities(): HasMany
    {
        return $this->hasMany(MarketOpportunity::class);
    }
}
