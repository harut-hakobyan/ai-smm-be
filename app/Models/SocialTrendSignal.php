<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

final class SocialTrendSignal extends Model
{
    protected $fillable = [
        'tenant_id',
        'uuid',
        'topic_key',
        'topic',
        'category',
        'summary',
        'angle_hint',
        'queries',
        'source_domains',
        'evidence',
        'evidence_count',
        'source_count',
        'freshness_score',
        'momentum_score',
        'relevance_score',
        'overall_score',
        'confidence',
        'status',
        'model',
        'first_seen_at',
        'last_seen_at',
        'expires_at',
    ];

    protected static function booted(): void
    {
        self::creating(static function (SocialTrendSignal $signal): void {
            $signal->uuid ??= (string) Str::uuid();
        });
    }

    protected function casts(): array
    {
        return [
            'queries' => 'array',
            'source_domains' => 'array',
            'evidence' => 'array',
            'evidence_count' => 'integer',
            'source_count' => 'integer',
            'freshness_score' => 'integer',
            'momentum_score' => 'integer',
            'relevance_score' => 'integer',
            'overall_score' => 'integer',
            'first_seen_at' => 'immutable_datetime',
            'last_seen_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
