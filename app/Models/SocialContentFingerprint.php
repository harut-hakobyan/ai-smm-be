<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class SocialContentFingerprint extends Model
{
    protected $fillable = [
        'tenant_id',
        'social_content_draft_id',
        'language',
        'content_type',
        'theme',
        'angle_family',
        'hook_family',
        'benefit_family',
        'cta_family',
        'semantic_summary',
        'tags',
        'fingerprint_hash',
    ];

    protected function casts(): array
    {
        return ['tags' => 'array'];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function draft(): BelongsTo
    {
        return $this->belongsTo(SocialContentDraft::class, 'social_content_draft_id');
    }
}
