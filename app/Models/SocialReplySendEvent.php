<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class SocialReplySendEvent extends Model
{
    protected $fillable = [
        'tenant_id',
        'social_reply_send_id',
        'user_id',
        'event',
        'status',
        'http_status',
        'message',
        'metadata',
    ];

    protected function casts(): array
    {
        return ['metadata' => 'array'];
    }

    public function send(): BelongsTo
    {
        return $this->belongsTo(SocialReplySend::class, 'social_reply_send_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
