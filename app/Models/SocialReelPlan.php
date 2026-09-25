<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

final class SocialReelPlan extends Model
{
    protected $fillable = [
        'uuid',
        'tenant_id',
        'calendar_item_id',
        'social_content_draft_id',
        'source_asset_id',
        'status',
        'confidence',
        'blueprint',
        'rationale',
        'model',
        'planned_at',
    ];

    protected static function booted(): void
    {
        self::creating(static function (SocialReelPlan $plan): void {
            $plan->uuid ??= (string) Str::uuid();
        });
    }

    protected function casts(): array
    {
        return [
            'blueprint' => 'array',
            'planned_at' => 'immutable_datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function calendarItem(): BelongsTo
    {
        return $this->belongsTo(SocialContentCalendarItem::class, 'calendar_item_id');
    }

    public function draft(): BelongsTo
    {
        return $this->belongsTo(SocialContentDraft::class, 'social_content_draft_id');
    }

    public function sourceAsset(): BelongsTo
    {
        return $this->belongsTo(SocialSourceAsset::class, 'source_asset_id');
    }
}
