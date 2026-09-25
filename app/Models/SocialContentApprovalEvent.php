<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class SocialContentApprovalEvent extends Model
{
    protected $fillable = [
        'tenant_id',
        'calendar_item_id',
        'user_id',
        'action',
        'from_status',
        'to_status',
        'locked_draft_id',
        'locked_visual_asset_id',
        'comment',
        'snapshot',
    ];

    protected function casts(): array
    {
        return [
            'snapshot' => 'array',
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

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function lockedDraft(): BelongsTo
    {
        return $this->belongsTo(SocialContentDraft::class, 'locked_draft_id');
    }

    public function lockedVisualAsset(): BelongsTo
    {
        return $this->belongsTo(SocialVisualAsset::class, 'locked_visual_asset_id');
    }
}
