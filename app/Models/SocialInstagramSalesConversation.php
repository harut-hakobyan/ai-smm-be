<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class SocialInstagramSalesConversation extends Model
{
    protected $fillable = [
        'tenant_id',
        'social_connection_id',
        'participant_hash',
        'status',
        'status_source',
        'confidence',
        'native_label',
        'first_inbound_event_id',
        'last_inbound_event_id',
        'last_signal_id',
        'social_sales_order_id',
        'latest_intent',
        'latest_planning_stage',
        'detected_order_amount',
        'detected_order_currency',
        'evidence_summary',
        'quality_score',
        'quality_band',
        'last_lost_sale_reason',
        'lost_sale_confidence',
        'lost_sale_evidence_summary',
        'lost_sale_at',
        'event_count',
        'lead_at',
        'high_intent_at',
        'order_candidate_at',
        'order_placed_at',
        'cancelled_at',
        'last_activity_at',
    ];

    protected function casts(): array
    {
        return [
            'detected_order_amount' => 'decimal:2',
            'quality_score' => 'integer',
            'event_count' => 'integer',
            'lost_sale_at' => 'immutable_datetime',
            'lead_at' => 'immutable_datetime',
            'high_intent_at' => 'immutable_datetime',
            'order_candidate_at' => 'immutable_datetime',
            'order_placed_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
            'last_activity_at' => 'immutable_datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(SocialConnection::class, 'social_connection_id');
    }

    public function firstInboundEvent(): BelongsTo
    {
        return $this->belongsTo(SocialInboundEvent::class, 'first_inbound_event_id');
    }

    public function lastInboundEvent(): BelongsTo
    {
        return $this->belongsTo(SocialInboundEvent::class, 'last_inbound_event_id');
    }

    public function lastSignal(): BelongsTo
    {
        return $this->belongsTo(SocialConversationSignal::class, 'last_signal_id');
    }

    public function salesOrder(): BelongsTo
    {
        return $this->belongsTo(SocialSalesOrder::class, 'social_sales_order_id');
    }
}
