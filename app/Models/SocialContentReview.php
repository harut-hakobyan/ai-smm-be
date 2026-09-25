<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class SocialContentReview extends Model
{
    protected $fillable = [
        'tenant_id',
        'social_content_draft_id',
        'status',
        'score',
        'factual_safety_score',
        'brand_fit_score',
        'language_quality_score',
        'repetition_safety_score',
        'rationale',
        'issues',
        'suggestions',
    ];

    protected function casts(): array
    {
        return [
            'score' => 'integer',
            'factual_safety_score' => 'integer',
            'brand_fit_score' => 'integer',
            'language_quality_score' => 'integer',
            'repetition_safety_score' => 'integer',
            'issues' => 'array',
            'suggestions' => 'array',
        ];
    }

    public function draft(): BelongsTo
    {
        return $this->belongsTo(SocialContentDraft::class, 'social_content_draft_id');
    }
}
