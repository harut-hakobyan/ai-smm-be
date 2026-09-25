<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

final class SocialInboundEvent extends Model
{
    protected $fillable = [
        'tenant_id',
        'social_connection_id',
        'platform',
        'source_kind',
        'source_hash',
        'external_event_id',
        'external_media_id',
        'sender_external_id',
        'sender_username',
        'body',
        'message_type',
        'context',
        'reply_eligible',
        'processing_status',
        'processing_error',
        'received_at',
        'processed_at',
    ];

    protected $hidden = [
        'sender_external_id',
    ];

    protected function casts(): array
    {
        return [
            'sender_external_id' => 'encrypted',
            'sender_username' => 'encrypted',
            'body' => 'encrypted',
            'context' => 'array',
            'reply_eligible' => 'boolean',
            'received_at' => 'immutable_datetime',
            'processed_at' => 'immutable_datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(SocialConnection::class, 'social_connection_id');
    }

    public function signal(): HasOne
    {
        return $this->hasOne(SocialConversationSignal::class);
    }

    public function replyDraft(): HasOne
    {
        return $this->hasOne(SocialReplyDraft::class);
    }

    public function replySend(): HasOne
    {
        return $this->hasOne(SocialReplySend::class);
    }
}
