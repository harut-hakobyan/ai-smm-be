<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class SocialMediaVisualProfile extends Model
{
    protected $fillable = [
        'tenant_id',
        'social_media_item_id',
        'scene_type',
        'composition',
        'human_presence',
        'lighting',
        'color_profile',
        'visual_energy',
        'authenticity',
        'text_overlay',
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
