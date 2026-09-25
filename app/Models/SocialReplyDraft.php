<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class SocialReplyDraft extends Model
{
    protected $fillable = [
        'tenant_id',
        'social_inbound_event_id',
        'channel',
        'status',
        'language',
        'body',
        'rationale',
        'safety_flags',
        'generated_at',
    ];

    protected function casts(): array
    {
        return [
            'body' => 'encrypted',
            'safety_flags' => 'array',
            'generated_at' => 'immutable_datetime',
        ];
    }

    public function inboundEvent(): BelongsTo
    {
        return $this->belongsTo(SocialInboundEvent::class, 'social_inbound_event_id');
    }
}
