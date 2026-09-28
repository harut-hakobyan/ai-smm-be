<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

final class PaidGrowthMetaActivationEvent extends Model
{
    protected $fillable = [
        'uuid',
        'tenant_id',
        'paid_growth_meta_execution_id',
        'requested_by_user_id',
        'status',
        'confirmation_snapshot',
        'preflight_snapshot',
        'remote_statuses',
        'result',
        'error',
        'activated_at',
        'rolled_back_at',
    ];

    protected static function booted(): void
    {
        self::creating(static function (
            PaidGrowthMetaActivationEvent $event,
        ): void {
            $event->uuid ??= (string) Str::uuid();
        });
    }

    protected function casts(): array
    {
        return [
            'confirmation_snapshot' => 'array',
            'preflight_snapshot' => 'array',
            'remote_statuses' => 'array',
            'result' => 'array',
            'activated_at' => 'immutable_datetime',
            'rolled_back_at' => 'immutable_datetime',
        ];
    }

    public function execution(): BelongsTo
    {
        return $this->belongsTo(
            PaidGrowthMetaExecution::class,
            'paid_growth_meta_execution_id',
        );
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_user_id');
    }
}
