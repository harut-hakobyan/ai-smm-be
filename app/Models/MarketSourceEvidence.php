<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class MarketSourceEvidence extends Model
{
    protected $table = 'market_source_evidence';

    protected $fillable = [
        'tenant_id', 'market_intelligence_run_id', 'source_type',
        'source_name', 'source_url', 'source_hash', 'title', 'excerpt',
        'published_at', 'observed_at', 'credibility_score', 'metadata',
    ];

    protected function casts(): array
    {
        return [
            'published_at' => 'immutable_datetime',
            'observed_at' => 'immutable_datetime',
            'credibility_score' => 'float',
            'metadata' => 'array',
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
