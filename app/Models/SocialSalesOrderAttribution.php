<?php
declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class SocialSalesOrderAttribution extends Model
{
    protected $fillable = [
        'tenant_id', 'social_sales_order_id', 'social_publication_id',
        'social_inbound_event_id', 'social_campaign_item_id',
        'paid_growth_meta_execution_id', 'revenue_opportunity_id',
        'attribution_method', 'confidence',
        'weight', 'attributed_revenue', 'evidence', 'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'weight' => 'decimal:5',
            'attributed_revenue' => 'decimal:2',
            'evidence' => 'array',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(SocialSalesOrder::class, 'social_sales_order_id');
    }

    public function publication(): BelongsTo
    {
        return $this->belongsTo(SocialPublication::class, 'social_publication_id');
    }

    public function inboundEvent(): BelongsTo
    {
        return $this->belongsTo(SocialInboundEvent::class, 'social_inbound_event_id');
    }

    public function campaignItem(): BelongsTo
    {
        return $this->belongsTo(SocialCampaignItem::class, 'social_campaign_item_id');
    }

    public function paidGrowthExecution(): BelongsTo
    {
        return $this->belongsTo(
            PaidGrowthMetaExecution::class,
            'paid_growth_meta_execution_id',
        );
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
