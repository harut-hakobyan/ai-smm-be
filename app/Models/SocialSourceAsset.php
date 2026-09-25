<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

final class SocialSourceAsset extends Model
{
    protected $fillable = [
        'uuid',
        'tenant_id',
        'created_by_user_id',
        'status',
        'asset_type',
        'source_type',
        'disk',
        'path',
        'original_name',
        'mime_type',
        'bytes',
        'width',
        'height',
        'duration_ms',
        'orientation',
        'title',
        'alt_text',
        'tags',
        'metadata',
    ];

    protected static function booted(): void
    {
        self::creating(static function (SocialSourceAsset $asset): void {
            $asset->uuid ??= (string) Str::uuid();
        });
    }

    protected function casts(): array
    {
        return [
            'bytes' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'duration_ms' => 'integer',
            'tags' => 'array',
            'metadata' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
