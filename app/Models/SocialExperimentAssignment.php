<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class SocialExperimentAssignment extends Model
{
    protected $fillable = [
        'tenant_id',
        'social_experiment_id',
        'social_experiment_variant_id',
        'social_content_draft_id',
        'social_publication_id',
        'assigned_at',
        'result_snapshot',
    ];

    protected function casts(): array
    {
        return [
            'assigned_at' => 'immutable_datetime',
            'result_snapshot' => 'array',
        ];
    }

    public function experiment(): BelongsTo
    {
        return $this->belongsTo(SocialExperiment::class, 'social_experiment_id');
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(SocialExperimentVariant::class, 'social_experiment_variant_id');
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
