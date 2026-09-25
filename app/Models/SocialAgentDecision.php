<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

final class SocialAgentDecision extends Model
{
    protected $fillable = [
        'uuid',
        'tenant_id',
        'smm_director_run_id',
        'social_content_draft_id',
        'social_publication_id',
        'agent',
        'decision_type',
        'outcome',
        'confidence',
        'rationale',
        'evidence',
        'context',
    ];

    protected static function booted(): void
    {
        self::creating(static function (SocialAgentDecision $decision): void {
            $decision->uuid ??= (string) Str::uuid();
        });
    }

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

    public function draft(): BelongsTo
    {
        return $this->belongsTo(SocialContentDraft::class, 'social_content_draft_id');
    }

    public function publication(): BelongsTo
    {
        return $this->belongsTo(SocialPublication::class, 'social_publication_id');
    }
}
