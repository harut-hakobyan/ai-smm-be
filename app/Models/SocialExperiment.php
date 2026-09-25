<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

final class SocialExperiment extends Model
{
    protected $fillable = [
        'uuid',
        'tenant_id',
        'status',
        'dimension',
        'objective',
        'hypothesis',
        'rationale',
        'planner_confidence',
        'min_posts_per_variant',
        'min_reach_per_variant',
        'max_days',
        'started_at',
        'completed_at',
        'result_summary',
    ];

    protected static function booted(): void
    {
        self::creating(static function (SocialExperiment $experiment): void {
            $experiment->uuid ??= (string) Str::uuid();
        });
    }

    protected function casts(): array
    {
        return [
            'min_posts_per_variant' => 'integer',
            'min_reach_per_variant' => 'integer',
            'max_days' => 'integer',
            'started_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
            'result_summary' => 'array',
        ];
    }

    public function variants(): HasMany
    {
        return $this->hasMany(SocialExperimentVariant::class);
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(SocialExperimentAssignment::class);
    }
}
