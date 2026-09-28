<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

final class PaidGrowthExecutionPackage extends Model
{
    protected $fillable = [
        'uuid',
        'tenant_id',
        'paid_growth_ad_draft_id',
        'created_by_user_id',
        'status',
        'version',
        'graph_version',
        'ad_account_id',
        'page_id',
        'instagram_actor_id',
        'pixel_id',
        'currency',
        'daily_budget_major',
        'daily_budget_minor',
        'copy_snapshot',
        'campaign_payload',
        'adset_payload',
        'creative_payload',
        'ad_payload',
        'readiness',
        'safety_constraints',
        'approved_by_user_id',
        'approved_at',
        'rejected_by_user_id',
        'rejected_at',
        'rejection_reason',
        'expires_at',
    ];

    protected static function booted(): void
    {
        self::creating(static function (PaidGrowthExecutionPackage $package): void {
            $package->uuid ??= (string) Str::uuid();
        });
    }

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'daily_budget_major' => 'decimal:2',
            'daily_budget_minor' => 'integer',
            'copy_snapshot' => 'array',
            'campaign_payload' => 'array',
            'adset_payload' => 'array',
            'creative_payload' => 'array',
            'ad_payload' => 'array',
            'readiness' => 'array',
            'safety_constraints' => 'array',
            'approved_at' => 'immutable_datetime',
            'rejected_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function draft(): BelongsTo
    {
        return $this->belongsTo(
            PaidGrowthAdDraft::class,
            'paid_growth_ad_draft_id',
        );
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }

    public function rejectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by_user_id');
    }
}
