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
        'idempotency_key',
        'graph_version',
        'ad_account_id',
        'source_asset_id',
        'image_hash',
        'campaign_id',
        'adset_id',
        'creative_id',
        'ad_id',
        'remote_statuses',
        'request_snapshot',
        'result',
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
            'remote_statuses' => 'array',
            'request_snapshot' => 'array',
            'result' => 'array',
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

    public function sourceAsset(): BelongsTo
    {
        return $this->belongsTo(SocialSourceAsset::class, 'source_asset_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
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
        )->latestOfMany();
    }

    public function snapshots(): HasMany
    {
        return $this->hasMany(
            PaidGrowthMetaExecutionSnapshot::class,
            'paid_growth_meta_execution_id',
        );
    }

    public function latestSnapshot(): HasOne
    {
        return $this->hasOne(
            PaidGrowthMetaExecutionSnapshot::class,
            'paid_growth_meta_execution_id',
        )->latestOfMany('observed_at');
    }
}
