<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

final class SocialVisualAsset extends Model
{
    protected $fillable = [
        'tenant_id', 'visual_generation_run_id', 'calendar_item_id',
        'social_content_draft_id', 'asset_group_uuid', 'supersedes_asset_id',
        'version', 'status', 'asset_type', 'purpose', 'disk', 'path',
        'mime_type', 'width', 'height', 'bytes', 'model', 'prompt_hash',
        'metadata', 'generated_at', 'approved_at', 'archived_at',
    ];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'bytes' => 'integer',
            'metadata' => 'array',
            'generated_at' => 'immutable_datetime',
            'approved_at' => 'immutable_datetime',
            'archived_at' => 'immutable_datetime',
        ];
    }

    public function draft(): BelongsTo
    {
        return $this->belongsTo(SocialContentDraft::class, 'social_content_draft_id');
    }

    public function calendarItem(): BelongsTo
    {
        return $this->belongsTo(SocialContentCalendarItem::class, 'calendar_item_id');
    }

    public function generationRun(): BelongsTo
    {
        return $this->belongsTo(SocialVisualGenerationRun::class, 'visual_generation_run_id');
    }

    public function supersedes(): BelongsTo
    {
        return $this->belongsTo(self::class, 'supersedes_asset_id');
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(self::class, 'supersedes_asset_id');
    }

    public function review(): HasOne
    {
        return $this->hasOne(SocialVisualReview::class);
    }
}
