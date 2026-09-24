<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class SocialMediaItem extends Model
{
    protected $fillable = [
        'tenant_id',
        'social_connection_id',
        'platform',
        'external_id',
        'media_type',
        'caption',
        'media_url',
        'thumbnail_url',
        'permalink',
        'published_at',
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
}
