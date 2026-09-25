<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class SocialPublicationEvent extends Model
{
    protected $fillable = [
        'tenant_id',
        'social_publication_id',
        'event',
        'status',
        'http_status',
        'message',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'http_status' => 'integer',
            'metadata' => 'array',
        ];
    }

    public function publication(): BelongsTo
    {
        return $this->belongsTo(SocialPublication::class, 'social_publication_id');
    }
}
