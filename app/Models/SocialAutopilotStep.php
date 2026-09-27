<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class SocialAutopilotStep extends Model
{
    protected $fillable = [
        'tenant_id',
        'social_autopilot_run_id',
        'sequence',
        'stage',
        'status',
        'attempt',
        'request',
        'result',
        'error',
        'started_at',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'attempt' => 'integer',
            'request' => 'array',
            'result' => 'array',
            'started_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
        ];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(
            SocialAutopilotRun::class,
            'social_autopilot_run_id',
        );
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(
            SocialAgentEvent::class,
            'social_autopilot_step_id',
        )->orderBy('id');
    }
}
