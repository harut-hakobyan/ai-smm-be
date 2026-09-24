<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class SocialMediaInsightSnapshot extends Model
{
    protected $fillable = [
        'tenant_id',
        'social_connection_id',
        'social_media_item_id',
        'snapshot_hour',
        'views',
        'reach',
        'likes',
        'comments',
        'saved',
        'shares',
        'total_interactions',
        'avg_watch_time_ms',
        'total_watch_time_ms',
        'raw_payload',
    ];

    protected function casts(): array
    {
        return [
            'snapshot_hour' => 'immutable_datetime',
            'raw_payload' => 'array',
        ];
    }

    public function mediaItem(): BelongsTo
    {
        return $this->belongsTo(SocialMediaItem::class, 'social_media_item_id');
    }

    public function socialConnection(): BelongsTo
    {
        return $this->belongsTo(SocialConnection::class);
    }
}
