<?php
declare(strict_types=1);
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class SocialConnection extends Model
{
    protected $fillable = [
        'tenant_id', 'platform', 'account_id', 'username', 'access_token', 'refresh_token',
        'scopes', 'status', 'connected_at', 'token_expires_at',
    ];

    protected $hidden = ['access_token', 'refresh_token'];

    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'refresh_token' => 'encrypted',
            'scopes' => 'array',
            'connected_at' => 'immutable_datetime',
            'token_expires_at' => 'immutable_datetime',
        ];
    }

    public function tenant(): BelongsTo { return $this->belongsTo(Tenant::class); }
}
