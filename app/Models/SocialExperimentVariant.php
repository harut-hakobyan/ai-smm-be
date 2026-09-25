<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class SocialExperimentVariant extends Model
{
    protected $fillable = [
        'tenant_id',
        'social_experiment_id',
        'key',
        'label',
        'instruction',
    ];

    public function experiment(): BelongsTo
    {
        return $this->belongsTo(SocialExperiment::class, 'social_experiment_id');
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(SocialExperimentAssignment::class);
    }
}
