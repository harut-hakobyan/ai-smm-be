<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class SocialAgentEvent extends Model
{
    protected $fillable = [
        'tenant_id',
        'social_autopilot_run_id',
        'social_autopilot_step_id',
        'agent_key',
        'event_type',
        'title',
        'message',
        'input_summary',
        'output_summary',
        'metadata',
        'occurred_at',
    ];

    protected function casts(): array
    {
        return [
            'input_summary' => 'array',
            'output_summary' => 'array',
            'metadata' => 'array',
            'occurred_at' => 'immutable_datetime',
        ];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(
            SocialAutopilotRun::class,
            'social_autopilot_run_id',
        );
    }

    public function step(): BelongsTo
    {
        return $this->belongsTo(
            SocialAutopilotStep::class,
            'social_autopilot_step_id',
        );
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
