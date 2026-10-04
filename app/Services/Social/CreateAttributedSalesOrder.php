<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\PaidGrowthMetaExecution;
use App\Models\SocialCampaignItem;
use App\Models\SocialInboundEvent;
use App\Models\SocialPublication;
use App\Models\SocialSalesOrder;
use App\Models\SocialSalesOrderAttribution;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CreateAttributedSalesOrder
{
    public function __construct(
        private readonly SyncInstagramSalesPipeline $salesPipeline,
    ) {
    }

    /** @param array<string,mixed> $data */
    public function create(
        Tenant $tenant,
        array $data,
        ?int $createdByUserId = null,
    ): SocialSalesOrder {
        return DB::transaction(function () use ($tenant, $data, $createdByUserId): SocialSalesOrder {
            $status = (string) ($data['status'] ?? 'confirmed');

            $order = SocialSalesOrder::query()->create([
                'tenant_id' => $tenant->id,
                'order_number' => $this->nullable($data['order_number'] ?? null),
                'external_order_id' => $this->nullable($data['external_order_id'] ?? null),
                'status' => $status,
                'source' => (string) ($data['source'] ?? 'manual'),
                'currency' => strtoupper((string) ($data['currency'] ?? 'AMD')),
                'subtotal' => isset($data['subtotal'])
                    ? round((float) $data['subtotal'], 2)
                    : null,
                'total_amount' => round((float) $data['total_amount'], 2),
                'customer_name' => $this->nullable($data['customer_name'] ?? null),
                'customer_phone' => $this->nullable($data['customer_phone'] ?? null),
                'notes' => $this->nullable($data['notes'] ?? null),
                'ordered_at' => $data['ordered_at'] ?? now(),
                'completed_at' => $status === 'completed' ? now() : null,
                'cancelled_at' => $status === 'cancelled' ? now() : null,
            ]);

            if ($this->hasAttributionInput($data)) {
                $this->attachAttribution(
                    $tenant,
                    $order,
                    $data,
                    $createdByUserId,
                );
            }

            return $this->loaded($order);
        });
    }

    /** @param array<string,mixed> $data */
    public function attachAttribution(
        Tenant $tenant,
        SocialSalesOrder $order,
        array $data,
        ?int $createdByUserId = null,
    ): SocialSalesOrderAttribution {
        abort_unless($order->tenant_id === $tenant->id, 404);

        $publication = $this->publication($tenant, $data['social_publication_id'] ?? null);
        $inbound = $this->inboundEvent($tenant, $data['social_inbound_event_id'] ?? null);
        $paidExecution = $this->paidExecution(
            $tenant,
            $data['paid_growth_meta_execution_id'] ?? null,
        );

        if (! $publication && $inbound?->external_media_id) {
            $publication = SocialPublication::query()
                ->where('tenant_id', $tenant->id)
                ->where('instagram_media_id', $inbound->external_media_id)
                ->latest('id')
                ->first();
        }

        $campaignItem = $publication
            ? $this->campaignItemForPublication($tenant, $publication)
            : null;

        $paidPlanItem = $paidExecution?->package?->draft?->item;
        $opportunityId = $this->nullable($data['revenue_opportunity_id'] ?? null)
            ?? $paidPlanItem?->revenue_opportunity_id
            ?? $campaignItem?->revenue_opportunity_id;

        if (! $publication
            && ! $inbound
            && ! $campaignItem
            && ! $paidExecution
            && ! $opportunityId) {
            throw ValidationException::withMessages([
                'attribution' => 'Link a publication, inbound event, paid Meta execution, or revenue opportunity.',
            ]);
        }

        $weight = round((float) ($data['attribution_weight'] ?? 1), 5);
        if ($weight <= 0 || $weight > 1) {
            throw ValidationException::withMessages([
                'attribution_weight' => 'Attribution weight must be greater than 0 and no more than 1.',
            ]);
        }

        $existingWeight = (float) SocialSalesOrderAttribution::query()
            ->where('tenant_id', $tenant->id)
            ->where('social_sales_order_id', $order->id)
            ->sum('weight');

        if ($existingWeight + $weight > 1.00001) {
            throw ValidationException::withMessages([
                'attribution_weight' => 'Combined attribution weight cannot exceed 100%.',
            ]);
        }

        $method = (string) ($data['attribution_method']
            ?? ($paidExecution
                ? 'paid_ad_linked'
                : ($inbound ? 'dm_linked' : 'manual')));
        $confidence = (string) ($data['attribution_confidence']
            ?? ($paidExecution
                ? 'medium'
                : ($inbound && $publication ? 'high' : ($publication ? 'medium' : 'low'))));

        $attribution = SocialSalesOrderAttribution::query()->create([
            'tenant_id' => $tenant->id,
            'social_sales_order_id' => $order->id,
            'social_publication_id' => $publication?->id,
            'social_inbound_event_id' => $inbound?->id,
            'social_campaign_item_id' => $campaignItem?->id,
            'paid_growth_meta_execution_id' => $paidExecution?->id,
            'revenue_opportunity_id' => $opportunityId,
            'attribution_method' => $method,
            'confidence' => $confidence,
            'weight' => $weight,
            'attributed_revenue' => round((float) $order->total_amount * $weight, 2),
            'evidence' => [
                'source' => $order->source,
                'publication_linked' => $publication !== null,
                'inbound_event_linked' => $inbound !== null,
                'campaign_item_linked' => $campaignItem !== null,
                'paid_growth_execution_linked' => $paidExecution !== null,
                'paid_growth_ad_id' => $paidExecution?->ad_id,
                'paid_growth_campaign_id' => $paidExecution?->campaign_id,
                'paid_growth_plan_item_id' => $paidPlanItem?->id,
                'created_at' => now()->toIso8601String(),
            ],
            'created_by_user_id' => $createdByUserId,
        ]);

        if ($inbound) {
            $this->salesPipeline->linkManualOrder($inbound, $order);
        }

        return $attribution;
    }

    public function syncPipelineStatus(SocialSalesOrder $order): void
    {
        $this->salesPipeline->syncOrderStatus($order);
    }

    public function recalculateAttributionRevenue(SocialSalesOrder $order): void
    {
        foreach ($order->attributions()->get() as $attribution) {
            $attribution->forceFill([
                'attributed_revenue' => round(
                    (float) $order->total_amount * (float) $attribution->weight,
                    2,
                ),
            ])->save();
        }
    }

    public function loaded(SocialSalesOrder $order): SocialSalesOrder
    {
        return $order->fresh()->load([
            'attributions.publication',
            'attributions.inboundEvent',
            'attributions.campaignItem',
            'attributions.paidGrowthExecution.package.draft.item',
        ]);
    }

    /** @param array<string,mixed> $data */
    private function hasAttributionInput(array $data): bool
    {
        return filled($data['social_publication_id'] ?? null)
            || filled($data['social_inbound_event_id'] ?? null)
            || filled($data['paid_growth_meta_execution_id'] ?? null)
            || filled($data['revenue_opportunity_id'] ?? null);
    }

    private function publication(Tenant $tenant, mixed $id): ?SocialPublication
    {
        if (! is_numeric($id)) {
            return null;
        }

        return SocialPublication::query()
            ->where('tenant_id', $tenant->id)
            ->whereKey((int) $id)
            ->firstOrFail();
    }

    private function inboundEvent(Tenant $tenant, mixed $id): ?SocialInboundEvent
    {
        if (! is_numeric($id)) {
            return null;
        }

        return SocialInboundEvent::query()
            ->where('tenant_id', $tenant->id)
            ->whereKey((int) $id)
            ->firstOrFail();
    }

    private function paidExecution(
        Tenant $tenant,
        mixed $id,
    ): ?PaidGrowthMetaExecution {
        if (! is_numeric($id)) {
            return null;
        }

        return PaidGrowthMetaExecution::query()
            ->where('tenant_id', $tenant->id)
            ->whereKey((int) $id)
            ->with('package.draft.item')
            ->firstOrFail();
    }

    private function campaignItemForPublication(
        Tenant $tenant,
        SocialPublication $publication,
    ): ?SocialCampaignItem {
        $publication->loadMissing('lockedDraft');
        $snapshot = is_array($publication->lockedDraft?->source_snapshot)
            ? $publication->lockedDraft->source_snapshot
            : [];
        $id = $snapshot['campaign_item_id'] ?? null;

        if (! is_numeric($id)) {
            return null;
        }

        return SocialCampaignItem::query()
            ->where('tenant_id', $tenant->id)
            ->whereKey((int) $id)
            ->first();
    }

    private function nullable(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);
        return $value === '' ? null : $value;
    }
}
