<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class MarketIntelligenceSignal extends Model
{
    protected $fillable = [
        'tenant_id', 'market_intelligence_run_id', 'signal_type',
        'subject_key', 'title', 'direction', 'score', 'confidence',
        'insight', 'evidence_source_ids', 'metadata', 'observed_at',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'score' => 'float',
            'confidence' => 'float',
            'evidence_source_ids' => 'array',
            'metadata' => 'array',
            'observed_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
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
