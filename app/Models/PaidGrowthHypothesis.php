<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

final class PaidGrowthHypothesis extends Model
{
    protected $fillable = [
        'uuid', 'tenant_id', 'hypothesis_key', 'product_key', 'field_key',
        'control_value', 'challenger_value', 'status', 'outcome_metric',
        'control_trials', 'control_successes', 'challenger_trials',
        'challenger_successes', 'control_alpha', 'control_beta',
        'challenger_alpha', 'challenger_beta', 'probability_challenger_better',
        'expected_lift_percent', 'confidence', 'evidence_count',
        'last_evidence_at', 'metadata',
    ];

    protected static function booted(): void
    {
        self::creating(static function (PaidGrowthHypothesis $model): void {
            $model->uuid ??= (string) Str::uuid();
        });
    }

    protected function casts(): array
    {
        return [
            'control_trials' => 'integer',
            'control_successes' => 'integer',
            'challenger_trials' => 'integer',
            'challenger_successes' => 'integer',
            'control_alpha' => 'float',
            'control_beta' => 'float',
            'challenger_alpha' => 'float',
            'challenger_beta' => 'float',
            'probability_challenger_better' => 'float',
            'expected_lift_percent' => 'float',
            'evidence_count' => 'integer',
            'last_evidence_at' => 'immutable_datetime',
            'metadata' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
