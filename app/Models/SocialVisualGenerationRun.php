<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class SocialVisualGenerationRun extends Model
{
    protected $fillable = [
        'tenant_id', 'calendar_plan_id', 'status', 'request', 'result',
        'error', 'started_at', 'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'request' => 'array',
            'result' => 'array',
            'started_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function calendarPlan(): BelongsTo
    {
        return $this->belongsTo(SocialContentCalendarPlan::class, 'calendar_plan_id');
    }

    public function assets(): HasMany
    {
        return $this->hasMany(SocialVisualAsset::class, 'visual_generation_run_id');
    }
}
