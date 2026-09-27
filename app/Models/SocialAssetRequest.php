<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

final class SocialAssetRequest extends Model
{
    protected $fillable = [
        'uuid',
        'tenant_id',
        'social_autopilot_run_id',
        'smm_director_run_id',
        'status',
        'asset_type',
        'subject',
        'quantity',
        'rationale',
        'match_terms',
        'strategy_context',
        'fulfilled_asset_ids',
        'requested_at',
        'fulfilled_at',
        'declined_at',
    ];

    protected static function booted(): void
    {
        self::creating(static function (SocialAssetRequest $request): void {
            $request->uuid ??= (string) Str::uuid();
            $request->requested_at ??= now();
        });
    }

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'match_terms' => 'array',
            'strategy_context' => 'array',
            'fulfilled_asset_ids' => 'array',
            'requested_at' => 'immutable_datetime',
            'fulfilled_at' => 'immutable_datetime',
            'declined_at' => 'immutable_datetime',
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

    public function directorRun(): BelongsTo
    {
        return $this->belongsTo(SmmDirectorRun::class, 'smm_director_run_id');
    }
}
