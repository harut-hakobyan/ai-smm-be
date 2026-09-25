<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class SocialContentCalendarItem extends Model
{
    protected $fillable = [
        'tenant_id',
        'calendar_plan_id',
        'social_content_draft_id',
        'sequence',
        'planned_for',
        'status',
        'slot_source',
        'slot_confidence',
        'rationale',
        'evidence',
    ];

    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'planned_for' => 'immutable_datetime',
            'evidence' => 'array',
        ];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(SocialContentCalendarPlan::class, 'calendar_plan_id');
    }

    public function draft(): BelongsTo
    {
        return $this->belongsTo(SocialContentDraft::class, 'social_content_draft_id');
    }

    public function visualAssets(): HasMany
    {
        return $this->hasMany(SocialVisualAsset::class, 'calendar_item_id');
    }
}
