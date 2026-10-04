<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\SocialConversationSignal;
use App\Models\SocialInboundEvent;
use App\Models\SocialInstagramSalesConversation;
use App\Models\Tenant;
use App\Services\Social\BuildConversationCommerceIntelligence;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;

final class ConversationIntelligenceController extends Controller
{
    public function index(
        Tenant $tenant,
        BuildConversationCommerceIntelligence $commerce,
    ): JsonResponse {
        $settings = $tenant->settings()->first();
        $commerceIntelligence = $commerce->build($tenant, 90);
        $connection = $tenant->socialConnections()
            ->where('platform', 'instagram')
            ->where('status', 'active')
            ->latest('id')
            ->first();

        $signals = SocialConversationSignal::query()
            ->where('tenant_id', $tenant->id)
            ->where('classified_at', '>=', now()->subDays(90))
            ->latest('classified_at')
            ->limit(500)
            ->get();

        $events = SocialInboundEvent::query()
            ->where('tenant_id', $tenant->id)
            ->with(['signal', 'replyDraft', 'replySend.approvedBy'])
            ->latest('received_at')
            ->limit(30)
            ->get();

        $salesConversations = SocialInstagramSalesConversation::query()
            ->where('tenant_id', $tenant->id)
            ->with(['lastInboundEvent', 'salesOrder'])
            ->latest('last_activity_at')
            ->limit(100)
            ->get();

        $leadBase = $salesConversations
            ->whereIn('status', [
                'lead',
                'high_intent',
                'order_candidate',
                'order_placed',
            ])
            ->count();
        $ordersPlaced = $salesConversations
            ->where('status', 'order_placed')
            ->count();

        return response()->json([
            'data' => [
                'enabled' => $settings?->conversation_intelligence_enabled === true,
                'instagram_sales_pipeline_enabled' =>
                    $settings?->instagram_sales_pipeline_enabled === true,
                'reply_drafts_enabled' => $settings?->reply_drafts_enabled === true,
                'reply_sending' => [
                    'global_enabled' => (bool) config('social.reply_send_enabled'),
                    'tenant_enabled' => $settings?->reply_sending_enabled === true,
                    'active' => (bool) config('social.reply_send_enabled')
                        && $settings?->reply_sending_enabled === true,
                ],
                'auto_reply_enabled' => false,
                'webhook' => [
                    'callback_url' => rtrim((string) config('app.url'), '/').
                        '/api/v1/webhooks/instagram',
                    'verify_token_configured' => filled(
                        config('social.instagram.webhook_verify_token'),
                    ),
                    'signature_secret_configured' => filled(
                        config('social.instagram.client_secret'),
                    ),
                    'connection_account_id' => $connection?->account_id,
                    'username' => $connection?->username,
                    'comments_scope' => $connection
                        ? in_array(
                            'instagram_business_manage_comments',
                            $connection->scopes ?? [],
                            true,
                        )
                        : false,
                    'messages_scope' => $connection
                        ? in_array(
                            'instagram_business_manage_messages',
                            $connection->scopes ?? [],
                            true,
                        )
                        : false,
                    'subscribed_fields' => $connection?->webhook_subscribed_fields ?? [],
                    'subscription_checked_at' => $connection?->webhook_subscription_checked_at?->toIso8601String(),
                    'last_webhook_at' => $connection?->last_webhook_at?->toIso8601String(),
                    'last_reconciled_at' => $connection?->last_conversation_reconciled_at?->toIso8601String(),
                    'reconcile_stats' => $connection?->conversation_reconcile_stats,
                    'reconcile_error' => $connection?->conversation_reconcile_error,
                ],
                'stats' => [
                    'signals' => $signals->count(),
                    'comments' => $signals->where('source_kind', 'comment')->count(),
                    'dms' => $signals->where('source_kind', 'dm')->count(),
                    'questions' => $signals->where('is_question', true)->count(),
                    'ready_to_contact' => $signals
                        ->where('planning_stage', 'ready_to_contact')
                        ->count(),
                    'failed_processing' => SocialInboundEvent::query()
                        ->where('tenant_id', $tenant->id)
                        ->where('processing_status', 'failed')
                        ->count(),
                ],
                'top_intents' => $this->intents($signals),
                'top_questions' => $this->questions($signals),
                'commerce_intelligence' => $commerceIntelligence,
                'sales_pipeline' => [
                    'enabled' => $settings?->instagram_sales_pipeline_enabled === true,
                    'stats' => [
                        'conversations' => $salesConversations->count(),
                        'leads' => $salesConversations->where('status', 'lead')->count(),
                        'high_intent' => $salesConversations
                            ->where('status', 'high_intent')
                            ->count(),
                        'order_candidates' => $salesConversations
                            ->where('status', 'order_candidate')
                            ->count(),
                        'order_placed' => $ordersPlaced,
                        'cancelled' => $salesConversations
                            ->where('status', 'cancelled')
                            ->count(),
                        'lead_to_order_percent' => $leadBase > 0
                            ? round(($ordersPlaced / $leadBase) * 100, 2)
                            : 0,
                    ],
                    'conversations' => $salesConversations
                        ->take(30)
                        ->map(static fn (
                            SocialInstagramSalesConversation $conversation
                        ): array => [
                            'id' => $conversation->id,
                            'status' => $conversation->status,
                            'status_source' => $conversation->status_source,
                            'confidence' => $conversation->confidence,
                            'native_label' => $conversation->native_label,
                            'latest_intent' => $conversation->latest_intent,
                            'latest_planning_stage' =>
                                $conversation->latest_planning_stage,
                            'detected_order_amount' =>
                                $conversation->detected_order_amount !== null
                                    ? (float) $conversation->detected_order_amount
                                    : null,
                            'detected_order_currency' =>
                                $conversation->detected_order_currency,
                            'evidence_summary' =>
                                $conversation->evidence_summary,
                            'quality_score' => $conversation->quality_score,
                            'quality_band' => $conversation->quality_band,
                            'lost_sale_reason' => $conversation->last_lost_sale_reason,
                            'lost_sale_confidence' => $conversation->lost_sale_confidence,
                            'lost_sale_evidence_summary' => $conversation->lost_sale_evidence_summary,
                            'lost_sale_at' => $conversation->lost_sale_at?->toIso8601String(),
                            'event_count' => $conversation->event_count,
                            'social_sales_order_id' =>
                                $conversation->social_sales_order_id,
                            'sales_order_status' =>
                                $conversation->salesOrder?->status,
                            'last_activity_at' =>
                                $conversation->last_activity_at?->toIso8601String(),
                            'last_event' => $conversation->lastInboundEvent ? [
                                'id' => $conversation->lastInboundEvent->id,
                                'sender_username' =>
                                    $conversation->lastInboundEvent->sender_username,
                                'body' => $conversation->lastInboundEvent->body,
                                'received_at' =>
                                    $conversation->lastInboundEvent
                                        ->received_at?->toIso8601String(),
                            ] : null,
                        ])
                        ->values()
                        ->all(),
                ],
                'recent_events' => $events
                    ->map(static fn (SocialInboundEvent $event): array => [
                        'id' => $event->id,
                        'source_kind' => $event->source_kind,
                        'sender_username' => $event->sender_username,
                        'body' => $event->body,
                        'message_type' => $event->message_type,
                        'reply_eligible' => $event->reply_eligible,
                        'processing_status' => $event->processing_status,
                        'processing_error' => $event->processing_error,
                        'received_at' => $event->received_at?->toIso8601String(),
                        'signal' => $event->signal ? [
                            'locale' => $event->signal->locale,
                            'intent' => $event->signal->intent,
                            'planning_stage' => $event->signal->planning_stage,
                            'is_question' => $event->signal->is_question,
                            'canonical_question' => $event->signal->canonical_question,
                            'content_opportunity' => $event->signal->content_opportunity,
                            'confidence' => $event->signal->confidence,
                            'sales_stage' => $event->signal->sales_stage,
                            'sales_confidence' => $event->signal->sales_confidence,
                            'explicit_order' => $event->signal->explicit_order,
                            'explicit_cancellation' =>
                                $event->signal->explicit_cancellation,
                            'detected_order_amount' =>
                                $event->signal->detected_order_amount !== null
                                    ? (float) $event->signal->detected_order_amount
                                    : null,
                            'detected_order_currency' =>
                                $event->signal->detected_order_currency,
                            'sales_evidence_summary' =>
                                $event->signal->sales_evidence_summary,
                            'commercial_quality_score' =>
                                $event->signal->commercial_quality_score,
                            'commercial_quality_band' =>
                                $event->signal->commercial_quality_band,
                            'lost_sale_reason' => $event->signal->lost_sale_reason,
                            'lost_sale_confidence' => $event->signal->lost_sale_confidence,
                            'lost_sale_evidence_summary' =>
                                $event->signal->lost_sale_evidence_summary,
                        ] : null,
                        'reply_draft' => $event->replyDraft ? [
                            'status' => $event->replyDraft->status,
                            'channel' => $event->replyDraft->channel,
                            'language' => $event->replyDraft->language,
                            'body' => $event->replyDraft->body,
                            'rationale' => $event->replyDraft->rationale,
                            'safety_flags' => $event->replyDraft->safety_flags ?? [],
                            'generated_at' => $event->replyDraft->generated_at?->toIso8601String(),
                        ] : null,
                        'reply_send' => $event->replySend ? [
                            'id' => $event->replySend->id,
                            'status' => $event->replySend->status,
                            'channel' => $event->replySend->channel,
                            'body' => $event->replySend->body_snapshot,
                            'attempt_count' => $event->replySend->attempt_count,
                            'external_reply_id' => $event->replySend->external_reply_id,
                            'last_error' => $event->replySend->last_error,
                            'sent_at' => $event->replySend->sent_at?->toIso8601String(),
                            'approved_by' => $event->replySend->approvedBy ? [
                                'id' => $event->replySend->approvedBy->id,
                                'name' => $event->replySend->approvedBy->name,
                            ] : null,
                        ] : null,
                    ])
                    ->values()
                    ->all(),
                'rules' => [
                    'private_inbox_text_encrypted_at_rest' => true,
                    'sender_ids_encrypted_at_rest' => true,
                    'sender_identity_sent_to_ai' => false,
                    'raw_messages_used_by_director' => false,
                    'ads_receive_aggregate_conversation_commerce_only' => true,
                    'sales_pipeline_automatic' => true,
                    'ai_order_placed_requires_explicit_high_confidence' => true,
                    'manual_order_overrides_ai_stage' => true,
                    'auto_reply' => false,
                    'human_send_requires_click' => true,
                    'uncertain_sends_auto_retry' => false,
                ],
            ],
        ]);
    }

    /** @return list<array<string,mixed>> */
    private function intents(Collection $signals): array
    {
        return $signals
            ->groupBy('intent')
            ->map(static fn (Collection $group, string $intent): array => [
                'intent' => $intent,
                'count' => $group->count(),
                'comments' => $group->where('source_kind', 'comment')->count(),
                'dms' => $group->where('source_kind', 'dm')->count(),
                'questions' => $group->where('is_question', true)->count(),
                'ready_to_contact' => $group
                    ->where('planning_stage', 'ready_to_contact')
                    ->count(),
                'confidence' => $group->count() >= 10
                    ? 'high'
                    : ($group->count() >= 4 ? 'medium' : 'low'),
            ])
            ->sortByDesc(static fn (array $row): array => [
                $row['confidence'] === 'high' ? 2 : ($row['confidence'] === 'medium' ? 1 : 0),
                $row['count'],
            ])
            ->take(12)
            ->values()
            ->all();
    }

    /** @return list<array<string,mixed>> */
    private function questions(Collection $signals): array
    {
        return $signals
            ->filter(static fn (SocialConversationSignal $signal): bool =>
                $signal->is_question
                && is_string($signal->canonical_question)
                && trim($signal->canonical_question) !== ''
            )
            ->groupBy(static fn (SocialConversationSignal $signal): string =>
                mb_strtolower(trim((string) $signal->canonical_question))
            )
            ->map(static function (Collection $group): array {
                $first = $group->first();

                return [
                    'question' => $first?->canonical_question,
                    'intent' => $first?->intent,
                    'count' => $group->count(),
                    'confidence' => $group->count() >= 5
                        ? 'high'
                        : ($group->count() >= 2 ? 'medium' : 'low'),
                ];
            })
            ->sortByDesc('count')
            ->take(12)
            ->values()
            ->all();
    }
}
