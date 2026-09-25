<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class SocialMediaVideoProfile extends Model
{
    protected $fillable = [
        'tenant_id',
        'social_media_item_id',
        'duration_ms',
        'width',
        'height',
        'orientation',
        'has_audio',
        'opening_scene_type',
        'dominant_scene_type',
        'human_presence',
        'lighting',
        'visual_energy',
        'scene_variety',
        'authenticity',
        'summary',
        'tags',
        'confidence',
        'model',
        'source_hash',
        'analyzed_at',
    ];

    protected function casts(): array
    {
        return [
            'duration_ms' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'has_audio' => 'boolean',
            'tags' => 'array',
            'analyzed_at' => 'immutable_datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function mediaItem(): BelongsTo
    {
        return $this->belongsTo(SocialMediaItem::class, 'social_media_item_id');
    }
}
