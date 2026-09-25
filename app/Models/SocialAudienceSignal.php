<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class SocialAudienceSignal extends Model
{
    protected $fillable = [
        'tenant_id',
        'social_media_item_id',
        'locale',
        'content_type',
        'primary_intent',
        'funnel_stage',
        'content_pillar',
        'hook_family',
        'topic',
        'motivation',
        'audience_tags',
        'rationale',
        'classification_source',
        'analyzed_at',
    ];

    protected function casts(): array
    {
        return [
            'audience_tags' => 'array',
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
