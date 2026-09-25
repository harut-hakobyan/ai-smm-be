<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

final class SocialCampaignPlan extends Model
{
    protected $fillable = [
        'tenant_id',
        'smm_director_run_id',
        'uuid',
        'status',
        'starts_on',
        'ends_on',
        'horizon_weeks',
        'objective',
        'campaign_theme',
        'narrative_arc',
        'rationale',
        'confidence',
        'strategy_snapshot',
        'model',
        'planned_at',
        'expires_at',
    ];

    protected static function booted(): void
    {
        self::creating(static function (SocialCampaignPlan $plan): void {
            $plan->uuid ??= (string) Str::uuid();
        });
    }

    protected function casts(): array
    {
        return [
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'horizon_weeks' => 'integer',
            'strategy_snapshot' => 'array',
            'planned_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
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

    public function items(): HasMany
    {
        return $this->hasMany(SocialCampaignItem::class);
    }
}
