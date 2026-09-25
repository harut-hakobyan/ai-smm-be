<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class SocialVisualReview extends Model
{
    protected $fillable = [
        'tenant_id', 'social_visual_asset_id', 'status', 'score',
        'brief_alignment_score', 'factual_visual_safety_score',
        'brand_fit_score', 'platform_fit_score', 'text_safety_score',
        'rationale', 'issues', 'suggestions',
    ];

    protected function casts(): array
    {
        return [
            'score' => 'integer',
            'brief_alignment_score' => 'integer',
            'factual_visual_safety_score' => 'integer',
            'brand_fit_score' => 'integer',
            'platform_fit_score' => 'integer',
            'text_safety_score' => 'integer',
            'issues' => 'array',
            'suggestions' => 'array',
        ];
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(SocialVisualAsset::class, 'social_visual_asset_id');
    }
}
