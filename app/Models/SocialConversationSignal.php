<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class SocialConversationSignal extends Model
{
    protected $fillable = [
        'tenant_id',
        'social_inbound_event_id',
        'source_kind',
        'locale',
        'intent',
        'planning_stage',
        'is_question',
        'canonical_question',
        'content_opportunity',
        'confidence',
        'sales_stage',
        'sales_confidence',
        'explicit_order',
        'explicit_cancellation',
        'detected_order_amount',
        'detected_order_currency',
        'sales_evidence_summary',
        'commercial_quality_score',
        'commercial_quality_band',
        'lost_sale_reason',
        'lost_sale_confidence',
        'lost_sale_evidence_summary',
        'classified_at',
    ];

    protected function casts(): array
    {
        return [
            'is_question' => 'boolean',
            'explicit_order' => 'boolean',
            'explicit_cancellation' => 'boolean',
            'detected_order_amount' => 'decimal:2',
            'commercial_quality_score' => 'integer',
            'classified_at' => 'immutable_datetime',
        ];
    }

    public function inboundEvent(): BelongsTo
    {
        return $this->belongsTo(SocialInboundEvent::class, 'social_inbound_event_id');
    }
}
