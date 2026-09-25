<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\SocialConversationSignal;
use App\Models\SocialInboundEvent;
use App\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;

final class ConversationIntelligenceController extends Controller
{
    public function index(Tenant $tenant): JsonResponse
    {
        $settings = $tenant->settings()->first();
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

        return response()->json([
            'data' => [
                'enabled' => $settings?->conversation_intelligence_enabled === true,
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
