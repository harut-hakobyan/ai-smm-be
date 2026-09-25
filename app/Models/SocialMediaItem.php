<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

final class SocialMediaItem extends Model
{
    protected $fillable = [
        'tenant_id',
        'social_connection_id',
        'platform',
        'external_id',
        'media_type',
        'media_product_type',
        'caption',
        'media_url',
        'thumbnail_url',
        'permalink',
        'published_at',
        'like_count',
        'comments_count',
        'raw_payload',
    ];

    protected function casts(): array
    {
        return [
            'published_at' => 'immutable_datetime',
            'raw_payload' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function socialConnection(): BelongsTo
    {
        return $this->belongsTo(SocialConnection::class);
    }

    public function insightSnapshots(): HasMany
    {
        return $this->hasMany(SocialMediaInsightSnapshot::class);
    }

    public function latestInsight(): HasOne
    {
        return $this->hasOne(SocialMediaInsightSnapshot::class)->latestOfMany('snapshot_hour');
    }

    public function visualProfile(): HasOne
    {
        return $this->hasOne(SocialMediaVisualProfile::class);
    }

    public function videoProfile(): HasOne
    {
        return $this->hasOne(SocialMediaVideoProfile::class);
    }

    public function publication(): HasOne
    {
        return $this->hasOne(
            SocialPublication::class,
            'social_media_item_id',
        );
    }
}
