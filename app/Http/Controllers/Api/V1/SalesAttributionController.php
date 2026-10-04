<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\PaidGrowthMetaExecution;
use App\Models\SocialCampaignItem;
use App\Models\SocialInboundEvent;
use App\Models\SocialPublication;
use App\Models\SocialSalesOrder;
use App\Models\Tenant;
use App\Services\Social\BuildSalesAttributionIntelligence;
use App\Services\Social\CreateAttributedSalesOrder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class SalesAttributionController extends Controller
{
    public function index(
        Request $request,
        Tenant $tenant,
        BuildSalesAttributionIntelligence $intelligence,
    ): JsonResponse {
        $this->ensureCanManage($request, $tenant);

        $orders = SocialSalesOrder::query()
            ->where('tenant_id', $tenant->id)
            ->with([
                'attributions.publication',
                'attributions.inboundEvent',
                'attributions.campaignItem',
                'attributions.paidGrowthExecution.package.draft.item',
            ])
            ->latest('ordered_at')
            ->latest('id')
            ->limit(200)
            ->get();

        $publications = SocialPublication::query()
            ->where('tenant_id', $tenant->id)
            ->whereNotNull('published_at')
            ->with('lockedDraft')
            ->latest('published_at')
            ->limit(80)
            ->get();

        $inbound = SocialInboundEvent::query()
            ->where('tenant_id', $tenant->id)
            ->with('signal')
            ->latest('received_at')
            ->limit(80)
            ->get();

        $paidExecutions = PaidGrowthMetaExecution::query()
            ->where('tenant_id', $tenant->id)
            ->whereNotNull('ad_id')
            ->with([
                'package.draft.item',
                'latestPerformanceSnapshot',
            ])
            ->latest('id')
            ->limit(80)
            ->get();

        return response()->json([
            'data' => [
                'summary' => $intelligence->build($tenant, 90),
                'orders' => $orders
                    ->map(fn (SocialSalesOrder $order): array => $this->orderRow($order))
                    ->values()
                    ->all(),
                'attribution_options' => [
                    'publications' => $publications
                        ->map(fn (SocialPublication $publication): array =>
                            $this->publicationOption($tenant, $publication)
                        )
                        ->values()
                        ->all(),
                    'inbound_events' => $inbound
                        ->map(static fn (SocialInboundEvent $event): array => [
                            'id' => $event->id,
                            'source_kind' => $event->source_kind,
                            'sender_username' => $event->sender_username,
                            'body' => $event->body,
                            'external_media_id' => $event->external_media_id,
                            'intent' => $event->signal?->intent,
                            'planning_stage' => $event->signal?->planning_stage,
                            'sales_stage' => $event->signal?->sales_stage,
                            'sales_confidence' => $event->signal?->sales_confidence,
                            'received_at' => $event->received_at?->toIso8601String(),
                        ])
                        ->all(),
                    'paid_meta_executions' => $paidExecutions
                        ->map(static function (PaidGrowthMetaExecution $execution): array {
                            $item = $execution->package?->draft?->item;
                            $snapshot = $execution->latestPerformanceSnapshot;
                            $derived = is_array($snapshot?->derived_metrics)
                                ? $snapshot->derived_metrics
                                : [];

                            return [
                                'id' => $execution->id,
                                'uuid' => $execution->uuid,
                                'status' => $execution->status,
                                'campaign_id' => $execution->campaign_id,
                                'adset_id' => $execution->adset_id,
                                'ad_id' => $execution->ad_id,
                                'plan_item_id' => $item?->id,
                                'product_name' => $item?->product_name,
                                'revenue_opportunity_id' => $item?->revenue_opportunity_id,
                                'commercial_goal' => $item?->commercial_goal,
                                'primary_kpi' => $item?->primary_kpi,
                                'currency' => $snapshot?->account_currency,
                                'spend' => $snapshot?->spend !== null
                                    ? (float) $snapshot->spend
                                    : null,
                                'impressions' => $snapshot?->impressions,
                                'message_conversations' => $derived['message_conversations'] ?? null,
                                'purchase_actions' => $derived['purchase_actions'] ?? null,
                                'observed_at' => $snapshot?->observed_at?->toIso8601String(),
                            ];
                        })
                        ->values()
                        ->all(),
                ],
            ],
        ]);
    }

    public function store(
        Request $request,
        Tenant $tenant,
        CreateAttributedSalesOrder $creator,
    ): JsonResponse {
        $this->ensureCanManage($request, $tenant);
        $validated = $request->validate($this->orderRules());

        $order = $creator->create(
            $tenant,
            $validated,
            $request->user()?->id,
        );

        return response()->json([
            'data' => $this->orderRow($order),
        ], 201);
    }

    public function update(
        Request $request,
        Tenant $tenant,
        SocialSalesOrder $salesOrder,
        CreateAttributedSalesOrder $creator,
    ): JsonResponse {
        $this->ensureCanManage($request, $tenant);
        abort_unless($salesOrder->tenant_id === $tenant->id, 404);

        $validated = $request->validate([
            'status' => ['sometimes', Rule::in(['pending', 'confirmed', 'completed', 'cancelled'])],
            'source' => ['sometimes', Rule::in(['instagram', 'website', 'manual', 'other'])],
            'currency' => ['sometimes', 'string', 'size:3'],
            'subtotal' => ['nullable', 'numeric', 'min:0', 'max:999999999999.99'],
            'total_amount' => ['sometimes', 'numeric', 'min:0', 'max:999999999999.99'],
            'order_number' => ['nullable', 'string', 'max:191'],
            'external_order_id' => ['nullable', 'string', 'max:191'],
            'customer_name' => ['nullable', 'string', 'max:500'],
            'customer_phone' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'ordered_at' => ['sometimes', 'date'],
        ]);

        DB::transaction(function () use ($salesOrder, $validated, $creator): void {
            $oldStatus = $salesOrder->status;
            $status = (string) ($validated['status'] ?? $oldStatus);

            $salesOrder->fill($validated);
            if (isset($validated['currency'])) {
                $salesOrder->currency = strtoupper((string) $validated['currency']);
            }
            $salesOrder->status = $status;
            $salesOrder->completed_at = $status === 'completed'
                ? ($salesOrder->completed_at ?? now())
                : null;
            $salesOrder->cancelled_at = $status === 'cancelled'
                ? ($salesOrder->cancelled_at ?? now())
                : null;
            $salesOrder->save();

            if (array_key_exists('total_amount', $validated)) {
                $creator->recalculateAttributionRevenue($salesOrder);
            }

            if (array_key_exists('status', $validated)) {
                $creator->syncPipelineStatus($salesOrder);
            }
        });

        return response()->json([
            'data' => $this->orderRow($creator->loaded($salesOrder)),
        ]);
    }

    public function addAttribution(
        Request $request,
        Tenant $tenant,
        SocialSalesOrder $salesOrder,
        CreateAttributedSalesOrder $creator,
    ): JsonResponse {
        $this->ensureCanManage($request, $tenant);
        abort_unless($salesOrder->tenant_id === $tenant->id, 404);

        $validated = $request->validate($this->attributionRules());
        $creator->attachAttribution(
            $tenant,
            $salesOrder,
            $validated,
            $request->user()?->id,
        );

        return response()->json([
            'data' => $this->orderRow($creator->loaded($salesOrder)),
        ], 201);
    }

    /** @return array<string,array<int,mixed>> */
    private function orderRules(): array
    {
        return [
            'status' => ['sometimes', Rule::in(['pending', 'confirmed', 'completed', 'cancelled'])],
            'source' => ['required', Rule::in(['instagram', 'website', 'manual', 'other'])],
            'currency' => ['required', 'string', 'size:3'],
            'subtotal' => ['nullable', 'numeric', 'min:0', 'max:999999999999.99'],
            'total_amount' => ['required', 'numeric', 'min:0', 'max:999999999999.99'],
            'order_number' => ['nullable', 'string', 'max:191'],
            'external_order_id' => ['nullable', 'string', 'max:191'],
            'customer_name' => ['nullable', 'string', 'max:500'],
            'customer_phone' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'ordered_at' => ['nullable', 'date'],
            ...$this->attributionRules(),
        ];
    }

    /** @return array<string,array<int,mixed>> */
    private function attributionRules(): array
    {
        return [
            'social_publication_id' => ['nullable', 'integer'],
            'social_inbound_event_id' => ['nullable', 'integer'],
            'paid_growth_meta_execution_id' => ['nullable', 'integer'],
            'revenue_opportunity_id' => ['nullable', 'string', 'max:191'],
            'attribution_method' => [
                'nullable',
                Rule::in([
                    'direct_link',
                    'dm_linked',
                    'paid_ad_linked',
                    'utm_linked',
                    'meta_conversion',
                    'manual',
                    'assisted',
                ]),
            ],
            'attribution_confidence' => [
                'nullable',
                Rule::in(['high', 'medium', 'low']),
            ],
            'attribution_weight' => ['nullable', 'numeric', 'gt:0', 'max:1'],
        ];
    }

    /** @return array<string,mixed> */
    private function orderRow(SocialSalesOrder $order): array
    {
        return [
            'id' => $order->id,
            'uuid' => $order->uuid,
            'order_number' => $order->order_number,
            'external_order_id' => $order->external_order_id,
            'status' => $order->status,
            'source' => $order->source,
            'currency' => $order->currency,
            'subtotal' => $order->subtotal !== null ? (float) $order->subtotal : null,
            'total_amount' => (float) $order->total_amount,
            'customer_name' => $order->customer_name,
            'customer_phone' => $order->customer_phone,
            'notes' => $order->notes,
            'ordered_at' => $order->ordered_at?->toIso8601String(),
            'completed_at' => $order->completed_at?->toIso8601String(),
            'cancelled_at' => $order->cancelled_at?->toIso8601String(),
            'created_at' => $order->created_at?->toIso8601String(),
            'attributions' => $order->attributions->map(static fn ($a): array => [
                'id' => $a->id,
                'social_publication_id' => $a->social_publication_id,
                'social_inbound_event_id' => $a->social_inbound_event_id,
                'social_campaign_item_id' => $a->social_campaign_item_id,
                'paid_growth_meta_execution_id' => $a->paid_growth_meta_execution_id,
                'revenue_opportunity_id' => $a->revenue_opportunity_id,
                'attribution_method' => $a->attribution_method,
                'confidence' => $a->confidence,
                'weight' => (float) $a->weight,
                'attributed_revenue' => (float) $a->attributed_revenue,
                'publication_permalink' => $a->publication?->permalink,
                'inbound_source_kind' => $a->inboundEvent?->source_kind,
                'commercial_goal' => $a->campaignItem?->commercial_goal
                    ?? $a->paidGrowthExecution?->package?->draft?->item?->commercial_goal,
                'primary_kpi' => $a->campaignItem?->primary_kpi
                    ?? $a->paidGrowthExecution?->package?->draft?->item?->primary_kpi,
                'offer_angle' => $a->campaignItem?->offer_angle,
                'paid_ad_id' => $a->paidGrowthExecution?->ad_id,
                'paid_campaign_id' => $a->paidGrowthExecution?->campaign_id,
                'paid_product_name' => $a->paidGrowthExecution?->package?->draft?->item?->product_name,
            ])->values()->all(),
        ];
    }

    /** @return array<string,mixed> */
    private function publicationOption(
        Tenant $tenant,
        SocialPublication $publication,
    ): array {
        $snapshot = is_array($publication->lockedDraft?->source_snapshot)
            ? $publication->lockedDraft->source_snapshot
            : [];
        $campaignItemId = $snapshot['campaign_item_id'] ?? null;
        $campaignItem = is_numeric($campaignItemId)
            ? SocialCampaignItem::query()
                ->where('tenant_id', $tenant->id)
                ->whereKey((int) $campaignItemId)
                ->first()
            : null;

        return [
            'id' => $publication->id,
            'instagram_media_id' => $publication->instagram_media_id,
            'permalink' => $publication->permalink,
            'published_at' => $publication->published_at?->toIso8601String(),
            'content_type' => $publication->lockedDraft?->content_type,
            'headline' => $publication->lockedDraft?->headline,
            'content_pillar' => $publication->lockedDraft?->content_pillar,
            'campaign_item_id' => $campaignItem?->id,
            'revenue_opportunity_id' => $campaignItem?->revenue_opportunity_id,
            'commercial_goal' => $campaignItem?->commercial_goal,
            'primary_kpi' => $campaignItem?->primary_kpi,
        ];
    }

    private function ensureCanManage(Request $request, Tenant $tenant): void
    {
        $membership = $request->user()
            ->tenants()
            ->whereKey($tenant->id)
            ->first();

        abort_unless(
            in_array($membership?->pivot?->role, ['owner', 'admin'], true),
            403,
        );
    }
}
