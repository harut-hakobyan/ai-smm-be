<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

final class PaidGrowthAdDraft extends Model
{
    protected $fillable = [
        'uuid',
        'tenant_id',
        'paid_growth_plan_id',
        'paid_growth_plan_item_id',
        'created_by_user_id',
        'status',
        'version',
        'objective_intent',
        'destination',
        'currency',
        'daily_budget',
        'selected_ad_account_id',
        'commercial_snapshot',
        'targeting_snapshot',
        'creative_snapshot',
        'meta_payload_preview',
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
        self::creating(static function (PaidGrowthAdDraft $draft): void {
            $draft->uuid ??= (string) Str::uuid();
        });
    }

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'daily_budget' => 'decimal:2',
            'commercial_snapshot' => 'array',
            'targeting_snapshot' => 'array',
            'creative_snapshot' => 'array',
            'meta_payload_preview' => 'array',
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

    public function plan(): BelongsTo
    {
        return $this->belongsTo(PaidGrowthPlan::class, 'paid_growth_plan_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(
            PaidGrowthPlanItem::class,
            'paid_growth_plan_item_id',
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
