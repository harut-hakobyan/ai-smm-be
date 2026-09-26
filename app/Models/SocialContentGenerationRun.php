<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class SocialContentGenerationRun extends Model
{
    protected $fillable = [
        'tenant_id',
        'smm_director_run_id',
        'status',
        'request',
        'result',
        'error',
        'started_at',
        'completed_at',
        'manual_archived_at',
    ];

    protected function casts(): array
    {
        return [
            'request' => 'array',
            'result' => 'array',
            'started_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
            'manual_archived_at' => 'immutable_datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function directorRun(): BelongsTo
    {
        return $this->belongsTo(SmmDirectorRun::class, 'smm_director_run_id');
    }

    public function drafts(): HasMany
    {
        return $this->hasMany(SocialContentDraft::class, 'generation_run_id');
    }
}
