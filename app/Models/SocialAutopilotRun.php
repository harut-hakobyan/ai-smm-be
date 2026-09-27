<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

final class SocialAutopilotRun extends Model
{
    protected $fillable = [
        'uuid',
        'tenant_id',
        'status',
        'trigger',
        'mode',
        'capability_snapshot',
        'request',
        'result',
        'error',
        'started_at',
        'completed_at',
    ];

    protected static function booted(): void
    {
        self::creating(static function (SocialAutopilotRun $run): void {
            $run->uuid ??= (string) Str::uuid();
        });
    }

    protected function casts(): array
    {
        return [
            'capability_snapshot' => 'array',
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

    public function steps(): HasMany
    {
        return $this->hasMany(SocialAutopilotStep::class)
            ->orderBy('sequence');
    }

    public function events(): HasMany
    {
        return $this->hasMany(
            SocialAgentEvent::class,
            'social_autopilot_run_id',
        )->orderBy('id');
    }
}
