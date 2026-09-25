<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class SocialAgentDecision extends Model
{
    protected $fillable = [
        'tenant_id',
        'smm_director_run_id',
        'decision_type',
        'outcome',
        'confidence',
        'rationale',
        'evidence',
        'context',
    ];

    protected function casts(): array
    {
        return [
            'evidence' => 'array',
            'context' => 'array',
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
}
