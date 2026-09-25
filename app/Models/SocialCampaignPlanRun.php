<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class SocialCampaignPlanRun extends Model
{
    protected $fillable = [
        'tenant_id',
        'smm_director_run_id',
        'social_campaign_plan_id',
        'status',
        'request',
        'result',
        'error',
        'started_at',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'request' => 'array',
            'result' => 'array',
            'started_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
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

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(SocialCampaignPlan::class, 'social_campaign_plan_id');
    }
}
