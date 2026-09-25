<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class SmmDirectorRun extends Model
{
    protected $fillable = [
        'tenant_id', 'smm_director_session_id', 'status', 'request',
        'context_snapshot', 'result', 'error', 'started_at', 'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'request' => 'array',
            'context_snapshot' => 'array',
            'result' => 'array',
            'started_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(SmmDirectorSession::class, 'smm_director_session_id');
    }
}
