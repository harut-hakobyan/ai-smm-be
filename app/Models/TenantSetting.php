<?php
declare(strict_types=1);
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class TenantSetting extends Model
{
    protected $fillable = [
        'tenant_id', 'autopilot_enabled', 'publishing_enabled',
        'conversation_intelligence_enabled', 'reply_drafts_enabled', 'reply_sending_enabled',
        'approval_mode', 'default_languages',
    ];

    protected $attributes = [
        'autopilot_enabled' => false,
        'publishing_enabled' => false,
        'conversation_intelligence_enabled' => true,
        'reply_drafts_enabled' => true,
        'reply_sending_enabled' => false,
        'approval_mode' => 'approval_required',
    ];

    protected function casts(): array
    {
        return [
            'autopilot_enabled' => 'boolean',
            'publishing_enabled' => 'boolean',
            'conversation_intelligence_enabled' => 'boolean',
            'reply_drafts_enabled' => 'boolean',
            'reply_sending_enabled' => 'boolean',
            'default_languages' => 'array',
        ];
    }

    public function tenant(): BelongsTo { return $this->belongsTo(Tenant::class); }
}
