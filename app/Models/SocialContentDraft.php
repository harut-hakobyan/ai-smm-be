<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

final class SocialContentDraft extends Model
{
    protected $fillable = [
        'tenant_id',
        'smm_director_run_id',
        'generation_run_id',
        'draft_group_uuid',
        'supersedes_draft_id',
        'version',
        'status',
        'language',
        'content_type',
        'funnel_stage',
        'target_audience',
        'content_pillar',
        'angle',
        'hook',
        'headline',
        'caption',
        'cta',
        'hashtags',
        'visual_brief',
        'source_snapshot',
        'approved_at',
        'archived_at',
    ];

    protected function casts(): array
    {
        return [
            'hashtags' => 'array',
            'source_snapshot' => 'array',
            'approved_at' => 'immutable_datetime',
            'archived_at' => 'immutable_datetime',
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

    public function generationRun(): BelongsTo
    {
        return $this->belongsTo(SocialContentGenerationRun::class, 'generation_run_id');
    }

    public function supersedes(): BelongsTo
    {
        return $this->belongsTo(self::class, 'supersedes_draft_id');
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(self::class, 'supersedes_draft_id');
    }

    public function review(): HasOne
    {
        return $this->hasOne(SocialContentReview::class);
    }

    public function visualAssets(): HasMany
    {
        return $this->hasMany(SocialVisualAsset::class, 'social_content_draft_id');
    }
}
