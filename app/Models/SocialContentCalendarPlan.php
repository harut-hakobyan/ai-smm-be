<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class SocialContentCalendarPlan extends Model
{
    protected $fillable = [
        'tenant_id',
        'smm_director_run_id',
        'generation_run_id',
        'status',
        'timezone',
        'starts_on',
        'ends_on',
        'recommended_posts_per_week',
        'planned_items',
        'confidence',
        'rationale',
        'evidence',
        'planning_snapshot',
        'planned_at',
    ];

    protected function casts(): array
    {
        return [
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'recommended_posts_per_week' => 'integer',
            'planned_items' => 'integer',
            'evidence' => 'array',
            'planning_snapshot' => 'array',
            'planned_at' => 'immutable_datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function directorRun(): BelongsTo
    {
        return $this->belongsTo(SmmDirectorRun::class, 'smm_director_run_id');
    }

    public function generationRun(): BelongsTo
    {
        return $this->belongsTo(SocialContentGenerationRun::class, 'generation_run_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(SocialContentCalendarItem::class, 'calendar_plan_id')
            ->orderBy('sequence');
    }

    public function visualGenerationRuns(): HasMany
    {
        return $this->hasMany(SocialVisualGenerationRun::class, 'calendar_plan_id');
    }
}
