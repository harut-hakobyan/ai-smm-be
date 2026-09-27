<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class SmmDirectorSession extends Model
{
    protected $fillable = [
        'tenant_id', 'provider', 'provider_session_id', 'provider_agent_id',
        'schema_version', 'status', 'last_error', 'last_used_at',
    ];

    protected function casts(): array
    {
        return [
            'schema_version' => 'integer',
            'last_used_at' => 'immutable_datetime',
        ];
    }

    public function tenant(): BelongsTo { return $this->belongsTo(Tenant::class); }
    public function runs(): HasMany { return $this->hasMany(SmmDirectorRun::class); }
}
