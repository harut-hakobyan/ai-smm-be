<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class SocialConversationSignal extends Model
{
    protected $fillable = [
        'tenant_id',
        'social_inbound_event_id',
        'source_kind',
        'locale',
        'intent',
        'planning_stage',
        'is_question',
        'canonical_question',
        'content_opportunity',
        'confidence',
        'classified_at',
    ];

    protected function casts(): array
    {
        return [
            'is_question' => 'boolean',
            'classified_at' => 'immutable_datetime',
        ];
    }

    public function inboundEvent(): BelongsTo
    {
        return $this->belongsTo(SocialInboundEvent::class, 'social_inbound_event_id');
    }
}
