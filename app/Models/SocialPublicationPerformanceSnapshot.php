<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class SocialPublicationPerformanceSnapshot extends Model
{
    protected $fillable = [
        'tenant_id',
        'social_publication_id',
        'social_media_item_id',
        'checkpoint',
        'target_at',
        'captured_at',
        'insight_snapshot_hour',
        'age_minutes',
        'views',
        'reach',
        'likes',
        'comments',
        'saved',
        'shares',
        'total_interactions',
        'avg_watch_time_ms',
        'total_watch_time_ms',
        'engagement_rate',
        'save_rate',
        'share_rate',
        'signal_score',
        'delta',
        'lineage',
    ];

    protected function casts(): array
    {
        return [
            'target_at' => 'immutable_datetime',
            'captured_at' => 'immutable_datetime',
            'insight_snapshot_hour' => 'immutable_datetime',
            'age_minutes' => 'integer',
            'views' => 'integer',
            'reach' => 'integer',
            'likes' => 'integer',
            'comments' => 'integer',
            'saved' => 'integer',
            'shares' => 'integer',
            'total_interactions' => 'integer',
            'avg_watch_time_ms' => 'integer',
            'total_watch_time_ms' => 'integer',
            'engagement_rate' => 'float',
            'save_rate' => 'float',
            'share_rate' => 'float',
            'signal_score' => 'float',
            'delta' => 'array',
            'lineage' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function publication(): BelongsTo
    {
        return $this->belongsTo(
            SocialPublication::class,
            'social_publication_id',
        );
    }

    public function mediaItem(): BelongsTo
    {
        return $this->belongsTo(
            SocialMediaItem::class,
            'social_media_item_id',
        );
    }
}
