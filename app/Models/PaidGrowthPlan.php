<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

final class PaidGrowthPlan extends Model
{
    protected $fillable = [
        'tenant_id',
        'paid_growth_run_id',
        'uuid',
        'status',
        'execution_mode',
        'objective',
        'currency',
        'suggested_daily_test_budget',
        'max_daily_budget_guardrail',
        'confidence',
        'summary',
        'rules',
        'planned_at',
    ];

    protected static function booted(): void
    {
        self::creating(static function (PaidGrowthPlan $plan): void {
            $plan->uuid ??= (string) Str::uuid();
        });
    }

    protected function casts(): array
    {
        return [
            'suggested_daily_test_budget' => 'decimal:2',
            'max_daily_budget_guardrail' => 'decimal:2',
            'confidence' => 'float',
            'rules' => 'array',
            'planned_at' => 'immutable_datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(PaidGrowthRun::class, 'paid_growth_run_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(PaidGrowthPlanItem::class)->orderBy('sequence');
    }
}
