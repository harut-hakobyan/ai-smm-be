<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class SocialLearningPattern extends Model
{
    protected $fillable = [
        'tenant_id', 'platform', 'dimension', 'value', 'scope_locale', 'sample_size',
        'total_reach', 'total_interactions', 'total_saved', 'total_shares', 'average_reach',
        'average_engagement_rate', 'average_save_rate', 'average_share_rate', 'signal_score',
        'confidence', 'evidence', 'first_observed_at', 'last_observed_at', 'refreshed_at',
    ];

    protected function casts(): array
    {
        return [
            'sample_size' => 'integer',
            'total_reach' => 'integer',
            'total_interactions' => 'integer',
            'total_saved' => 'integer',
            'total_shares' => 'integer',
            'average_reach' => 'integer',
            'average_engagement_rate' => 'float',
            'average_save_rate' => 'float',
            'average_share_rate' => 'float',
            'signal_score' => 'float',
            'evidence' => 'array',
            'first_observed_at' => 'immutable_datetime',
            'last_observed_at' => 'immutable_datetime',
            'refreshed_at' => 'immutable_datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
