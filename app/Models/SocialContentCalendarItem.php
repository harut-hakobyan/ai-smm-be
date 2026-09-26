<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

final class SocialContentCalendarItem extends Model
{
    protected $fillable = [
        'tenant_id',
        'calendar_plan_id',
        'social_content_draft_id',
        'locked_draft_id',
        'locked_visual_asset_id',
        'approved_by_user_id',
        'sequence',
        'planned_for',
        'status',
        'approval_status',
        'approved_at',
        'ready_to_publish_at',
        'calendar_archived_at',
        'approval_archived_at',
        'publisher_archived_at',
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
            'approved_at' => 'immutable_datetime',
            'ready_to_publish_at' => 'immutable_datetime',
            'calendar_archived_at' => 'immutable_datetime',
            'approval_archived_at' => 'immutable_datetime',
            'publisher_archived_at' => 'immutable_datetime',
            'evidence' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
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

    public function lockedDraft(): BelongsTo
    {
        return $this->belongsTo(SocialContentDraft::class, 'locked_draft_id');
    }

    public function lockedVisualAsset(): BelongsTo
    {
        return $this->belongsTo(SocialVisualAsset::class, 'locked_visual_asset_id');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }

    public function approvalEvents(): HasMany
    {
        return $this->hasMany(SocialContentApprovalEvent::class, 'calendar_item_id')
            ->latest('id');
    }

    public function publication(): HasOne
    {
        return $this->hasOne(SocialPublication::class, 'calendar_item_id');
    }

    public function isReadyToPublish(): bool
    {
        return $this->calendar_archived_at === null
            && $this->approval_archived_at === null
            && $this->publisher_archived_at === null
            && $this->approval_status === 'approved'
            && $this->locked_draft_id !== null
            && $this->locked_visual_asset_id !== null
            && $this->ready_to_publish_at !== null;
    }
}
