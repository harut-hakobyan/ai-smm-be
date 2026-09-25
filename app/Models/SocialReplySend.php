<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class SocialReplySend extends Model
{
    protected $fillable = [
        'tenant_id',
        'social_inbound_event_id',
        'social_reply_draft_id',
        'social_connection_id',
        'approved_by_user_id',
        'channel',
        'status',
        'body_snapshot',
        'attempt_count',
        'external_reply_id',
        'last_error',
        'sent_at',
    ];

    protected function casts(): array
    {
        return [
            'body_snapshot' => 'encrypted',
            'sent_at' => 'immutable_datetime',
        ];
    }

    public function inboundEvent(): BelongsTo
    {
        return $this->belongsTo(SocialInboundEvent::class, 'social_inbound_event_id');
    }

    public function replyDraft(): BelongsTo
    {
        return $this->belongsTo(SocialReplyDraft::class, 'social_reply_draft_id');
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(SocialConnection::class, 'social_connection_id');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(SocialReplySendEvent::class);
    }
}
