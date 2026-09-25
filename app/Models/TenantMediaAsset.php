<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

final class TenantMediaAsset extends Model
{
    protected $fillable = [
        'uuid',
        'tenant_id',
        'status',
        'kind',
        'source_type',
        'disk',
        'path',
        'original_name',
        'mime_type',
        'width',
        'height',
        'duration_ms',
        'bytes',
        'sha256',
        'alt_text',
        'metadata',
        'imported_at',
    ];

    protected static function booted(): void
    {
        self::creating(static function (TenantMediaAsset $asset): void {
            $asset->uuid ??= (string) Str::uuid();
        });
    }

    protected function casts(): array
    {
        return [
            'width' => 'integer',
            'height' => 'integer',
            'duration_ms' => 'integer',
            'bytes' => 'integer',
            'metadata' => 'array',
            'imported_at' => 'immutable_datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function isVideo(): bool
    {
        return $this->kind === 'video';
    }

    public function isImage(): bool
    {
        return $this->kind === 'image';
    }
}
