<?php
declare(strict_types=1);
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class SocialConnection extends Model
{
    protected $fillable = [
        'tenant_id', 'platform', 'account_id', 'username', 'access_token', 'refresh_token',
        'scopes', 'profile_data', 'status', 'connected_at', 'token_expires_at', 'last_synced_at', 'sync_error',
    ];

    protected $hidden = ['access_token', 'refresh_token'];

    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'refresh_token' => 'encrypted',
            'scopes' => 'array',
            'profile_data' => 'array',
            'connected_at' => 'immutable_datetime',
            'token_expires_at' => 'immutable_datetime',
            'last_synced_at' => 'immutable_datetime',
        ];
    }

    public function tenant(): BelongsTo { return $this->belongsTo(Tenant::class); }
    public function mediaItems(): HasMany { return $this->hasMany(SocialMediaItem::class); }
    public function publications(): HasMany { return $this->hasMany(SocialPublication::class); }
    public function inboundEvents(): HasMany { return $this->hasMany(SocialInboundEvent::class); }
}
