<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class SocialPublication extends Model
{
    protected $fillable = [
        'tenant_id',
        'calendar_item_id',
        'social_connection_id',
        'locked_draft_id',
        'locked_visual_asset_id',
        'idempotency_key',
        'status',
        'scheduled_for',
        'attempt_count',
        'next_attempt_at',
        'instagram_container_id',
        'carousel_state',
        'instagram_media_id',
        'social_media_item_id',
        'permalink',
        'last_error',
        'published_at',
        'failed_at',
        'archived_at',
    ];

    protected function casts(): array
    {
        return [
            'scheduled_for' => 'immutable_datetime',
            'attempt_count' => 'integer',
            'next_attempt_at' => 'immutable_datetime',
            'carousel_state' => 'array',
            'published_at' => 'immutable_datetime',
            'failed_at' => 'immutable_datetime',
            'archived_at' => 'immutable_datetime',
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

    public function connection(): BelongsTo
    {
        return $this->belongsTo(SocialConnection::class, 'social_connection_id');
    }

    public function lockedDraft(): BelongsTo
    {
        return $this->belongsTo(SocialContentDraft::class, 'locked_draft_id');
    }

    public function lockedVisualAsset(): BelongsTo
    {
        return $this->belongsTo(SocialVisualAsset::class, 'locked_visual_asset_id');
    }

    public function mediaItem(): BelongsTo
    {
        return $this->belongsTo(
            SocialMediaItem::class,
            'social_media_item_id',
        );
    }

    public function performanceSnapshots(): HasMany
    {
        return $this->hasMany(
            SocialPublicationPerformanceSnapshot::class,
            'social_publication_id',
        )->orderBy('target_at');
    }

    public function events(): HasMany
    {
        return $this->hasMany(SocialPublicationEvent::class, 'social_publication_id')
            ->latest('id');
    }
}
