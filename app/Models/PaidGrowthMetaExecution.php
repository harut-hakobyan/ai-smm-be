<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

final class PaidGrowthMetaExecution extends Model
{
    protected $fillable = [
        'uuid',
        'tenant_id',
        'paid_growth_execution_package_id',
        'created_by_user_id',
        'status',
        'mode',
        'graph_version',
        'ad_account_id',
        'source_asset_id',
        'image_hash',
        'campaign_id',
        'adset_id',
        'creative_id',
        'ad_id',
        'package_snapshot_hash',
        'preflight',
        'responses',
        'remote_status',
        'last_remote_synced_at',
        'safety_violation_at',
        'remote_delete_requested_by_user_id',
        'remote_deleted_at',
        'remote_delete_audit',
        'rollback',
        'safety_snapshot',
        'error',
        'started_at',
        'completed_at',
    ];

    protected static function booted(): void
    {
        self::creating(static function (PaidGrowthMetaExecution $execution): void {
            $execution->uuid ??= (string) Str::uuid();
        });
    }

    protected function casts(): array
    {
        return [
            'preflight' => 'array',
            'responses' => 'array',
            'remote_status' => 'array',
            'last_remote_synced_at' => 'immutable_datetime',
            'safety_violation_at' => 'immutable_datetime',
            'remote_deleted_at' => 'immutable_datetime',
            'remote_delete_audit' => 'array',
            'rollback' => 'array',
            'safety_snapshot' => 'array',
            'started_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(
            PaidGrowthExecutionPackage::class,
            'paid_growth_execution_package_id',
        );
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }


    public function performanceSnapshots(): HasMany
    {
        return $this->hasMany(
            PaidGrowthMetaPerformanceSnapshot::class,
            'paid_growth_meta_execution_id',
        );
    }

    public function latestPerformanceSnapshot(): HasOne
    {
        return $this->hasOne(
            PaidGrowthMetaPerformanceSnapshot::class,
            'paid_growth_meta_execution_id',
        )->latestOfMany('observed_at');
    }


    public function activationEvents(): HasMany
    {
        return $this->hasMany(
            PaidGrowthMetaActivationEvent::class,
            'paid_growth_meta_execution_id',
        );
    }

    public function latestActivationEvent(): HasOne
    {
        return $this->hasOne(
            PaidGrowthMetaActivationEvent::class,
            'paid_growth_meta_execution_id',
        )->latestOfMany('id');
    }
}
