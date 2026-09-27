<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

final class SocialRevenueIntelligenceRun extends Model
{
    protected $fillable = [
        'uuid',
        'tenant_id',
        'social_autopilot_run_id',
        'status',
        'request',
        'context_snapshot',
        'result',
        'error',
        'started_at',
        'completed_at',
    ];

    protected static function booted(): void
    {
        self::creating(static function (SocialRevenueIntelligenceRun $run): void {
            $run->uuid ??= (string) Str::uuid();
        });
    }

    protected function casts(): array
    {
        return [
            'request' => 'array',
            'context_snapshot' => 'array',
            'result' => 'array',
            'started_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function autopilotRun(): BelongsTo
    {
        return $this->belongsTo(SocialAutopilotRun::class, 'social_autopilot_run_id');
    }
}
