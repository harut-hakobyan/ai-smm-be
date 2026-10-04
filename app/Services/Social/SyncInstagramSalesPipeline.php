<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialConversationSignal;
use App\Models\SocialInboundEvent;
use App\Models\SocialInstagramSalesConversation;
use App\Models\SocialSalesOrder;
use Illuminate\Support\Facades\DB;

final class SyncInstagramSalesPipeline
{
    /** @return array<string,mixed> */
    public function contextForEvent(SocialInboundEvent $event): array
    {
        if ($event->source_kind !== 'dm' || ! $event->sender_external_id) {
            return [
                'available' => false,
                'prior_status' => 'new',
            ];
        }

        $conversation = SocialInstagramSalesConversation::query()
            ->where('tenant_id', $event->tenant_id)
            ->where('social_connection_id', $event->social_connection_id)
            ->where('participant_hash', $this->participantHash($event))
            ->first();

        if (! $conversation) {
            return [
                'available' => false,
                'prior_status' => 'new',
            ];
        }

        return [
            'available' => true,
            'prior_status' => $conversation->status,
            'prior_status_source' => $conversation->status_source,
            'prior_confidence' => $conversation->confidence,
            'prior_intent' => $conversation->latest_intent,
            'prior_planning_stage' => $conversation->latest_planning_stage,
            'prior_detected_order_amount' => $conversation->detected_order_amount !== null
                ? (float) $conversation->detected_order_amount
                : null,
            'prior_detected_order_currency' => $conversation->detected_order_currency,
            'prior_evidence_summary' => $conversation->evidence_summary,
            'linked_manual_order' => $conversation->social_sales_order_id !== null,
        ];
    }

    public function sync(
        SocialInboundEvent $event,
        SocialConversationSignal $signal,
    ): ?SocialInstagramSalesConversation {
        if ($event->source_kind !== 'dm' || ! $event->sender_external_id) {
            return null;
        }

        $event->loadMissing('tenant.settings');

        if ($event->tenant?->settings?->instagram_sales_pipeline_enabled !== true) {
            return null;
        }

        $participantHash = $this->participantHash($event);

        return DB::transaction(function () use (
            $event,
            $signal,
            $participantHash,
        ): SocialInstagramSalesConversation {
            $conversation = SocialInstagramSalesConversation::query()
                ->lockForUpdate()
                ->firstOrNew([
                    'tenant_id' => $event->tenant_id,
                    'social_connection_id' => $event->social_connection_id,
                    'participant_hash' => $participantHash,
                ]);

            $isNewEvent = (int) ($conversation->last_inbound_event_id ?? 0)
                !== (int) $event->id;

            $native = $this->nativeStage($event);
            [$stage, $source, $confidence] = $native
                ?? $this->aiStage($conversation, $signal);

            $current = $conversation->exists
                ? (string) $conversation->status
                : 'new';
            $currentSource = $conversation->exists
                ? (string) $conversation->status_source
                : null;
            $currentConfidence = $conversation->exists
                ? (string) $conversation->confidence
                : null;

            $stage = $this->transition(
                $current,
                $stage,
                $signal,
                $source,
                $currentSource,
            );

            if ($conversation->exists
                && $stage === $current
                && $source === 'ai') {
                $source = $currentSource ?: $source;
                $confidence = $currentConfidence ?: $confidence;
            }

            $now = now();

            if (! $conversation->exists) {
                $conversation->first_inbound_event_id = $event->id;
                $conversation->event_count = 0;
            }

            $conversation->forceFill([
                'status' => $stage,
                'status_source' => $source,
                'confidence' => $confidence,
                'native_label' => $native
                    ? $this->nativeLabel($event)
                    : $conversation->native_label,
                'last_inbound_event_id' => $event->id,
                'last_signal_id' => $signal->id,
                'latest_intent' => $signal->intent,
                'latest_planning_stage' => $signal->planning_stage,
                'detected_order_amount' => $signal->detected_order_amount
                    ?? $conversation->detected_order_amount,
                'detected_order_currency' => $signal->detected_order_currency
                    ?? $conversation->detected_order_currency,
                'evidence_summary' => $signal->sales_evidence_summary
                    ?? $conversation->evidence_summary,
                'quality_score' => $this->conversationQualityScore($stage, $signal),
                'quality_band' => $this->qualityBand(
                    $this->conversationQualityScore($stage, $signal),
                ),
                'last_lost_sale_reason' => $stage === 'order_placed'
                    ? null
                    : ($signal->lost_sale_reason ?? $conversation->last_lost_sale_reason),
                'lost_sale_confidence' => $stage === 'order_placed'
                    ? null
                    : ($signal->lost_sale_confidence ?? $conversation->lost_sale_confidence),
                'lost_sale_evidence_summary' => $stage === 'order_placed'
                    ? null
                    : ($signal->lost_sale_evidence_summary
                        ?? $conversation->lost_sale_evidence_summary),
                'lost_sale_at' => $stage === 'order_placed'
                    ? null
                    : ($signal->lost_sale_reason !== null
                        ? $now
                        : $conversation->lost_sale_at),
                'event_count' => (int) $conversation->event_count + ($isNewEvent ? 1 : 0),
                'last_activity_at' => $event->received_at ?? $now,
            ]);

            $this->stampMilestone($conversation, $stage, $now);
            $conversation->save();

            return $conversation->refresh();
        });
    }

    public function linkManualOrder(
        SocialInboundEvent $event,
        SocialSalesOrder $order,
    ): ?SocialInstagramSalesConversation {
        if ($event->source_kind !== 'dm' || ! $event->sender_external_id) {
            return null;
        }

        $participantHash = $this->participantHash($event);

        return DB::transaction(function () use (
            $event,
            $order,
            $participantHash,
        ): SocialInstagramSalesConversation {
            $conversation = SocialInstagramSalesConversation::query()
                ->lockForUpdate()
                ->firstOrNew([
                    'tenant_id' => $event->tenant_id,
                    'social_connection_id' => $event->social_connection_id,
                    'participant_hash' => $participantHash,
                ]);

            $now = now();
            $stage = match ($order->status) {
                'cancelled' => 'cancelled',
                'pending' => 'order_candidate',
                default => 'order_placed',
            };

            if (! $conversation->exists) {
                $conversation->first_inbound_event_id = $event->id;
                $conversation->event_count = 1;
            }

            $conversation->forceFill([
                'status' => $stage,
                'status_source' => 'manual_order',
                'confidence' => 'high',
                'last_inbound_event_id' => $event->id,
                'social_sales_order_id' => $order->id,
                'quality_score' => in_array($stage, ['order_placed'], true) ? 100 : 82,
                'quality_band' => $stage === 'order_placed' ? 'order' : 'high_intent',
                'last_lost_sale_reason' => $stage === 'order_placed' ? null : $conversation->last_lost_sale_reason,
                'lost_sale_confidence' => $stage === 'order_placed' ? null : $conversation->lost_sale_confidence,
                'lost_sale_evidence_summary' => $stage === 'order_placed' ? null : $conversation->lost_sale_evidence_summary,
                'lost_sale_at' => $stage === 'order_placed' ? null : $conversation->lost_sale_at,
                'last_activity_at' => $event->received_at ?? $now,
            ]);

            $this->stampMilestone($conversation, $stage, $now);
            $conversation->save();

            return $conversation->refresh();
        });
    }

    public function syncOrderStatus(SocialSalesOrder $order): void
    {
        $order->loadMissing('attributions.inboundEvent');

        foreach ($order->attributions as $attribution) {
            $event = $attribution->inboundEvent;
            if (! $event
                || $event->source_kind !== 'dm'
                || ! $event->sender_external_id) {
                continue;
            }

            $this->linkManualOrder($event, $order);
        }
    }

    private function participantHash(SocialInboundEvent $event): string
    {
        return hash_hmac(
            'sha256',
            $event->social_connection_id.'|'.$event->sender_external_id,
            (string) config('app.key'),
        );
    }

    /**
     * @return array{0:string,1:string,2:string}|null
     */
    private function nativeStage(SocialInboundEvent $event): ?array
    {
        $label = $this->nativeLabel($event);
        if ($label === null) {
            return null;
        }

        $normalized = mb_strtolower(trim($label));

        if (in_array($normalized, ['lead', 'лид'], true)) {
            return ['lead', 'instagram_native', 'high'];
        }

        if (in_array($normalized, [
            'order placed',
            'placed order',
            'размещен заказ',
            'размещён заказ',
        ], true)) {
            return ['order_placed', 'instagram_native', 'high'];
        }

        return null;
    }

    private function nativeLabel(SocialInboundEvent $event): ?string
    {
        $context = is_array($event->context) ? $event->context : [];

        foreach ([
            'instagram_sales_label',
            'native_sales_label',
            'conversation_label',
        ] as $key) {
            $value = $context[$key] ?? null;
            if (is_string($value) && trim($value) !== '') {
                return mb_substr(trim($value), 0, 128);
            }
        }

        return null;
    }

    /**
     * @return array{0:string,1:string,2:string}
     */
    private function aiStage(
        SocialInstagramSalesConversation $conversation,
        SocialConversationSignal $signal,
    ): array {
        $stage = in_array($signal->sales_stage, [
            'none',
            'lead',
            'high_intent',
            'order_candidate',
            'order_placed',
            'cancelled',
        ], true)
            ? (string) $signal->sales_stage
            : 'none';

        $confidence = in_array($signal->sales_confidence, [
            'low',
            'medium',
            'high',
        ], true)
            ? (string) $signal->sales_confidence
            : 'low';

        if ($stage === 'order_placed'
            && (! $signal->explicit_order || $confidence !== 'high')) {
            $stage = 'order_candidate';
        }

        if ($stage === 'cancelled'
            && (! $signal->explicit_cancellation || $confidence !== 'high')) {
            $stage = (string) ($conversation->status ?: 'none');
        }

        return [$stage, 'ai', $confidence];
    }

    private function transition(
        string $current,
        string $proposed,
        SocialConversationSignal $signal,
        string $source,
        ?string $currentSource = null,
    ): string {
        if ($currentSource === 'manual_order' && $source !== 'manual_order') {
            return $current;
        }

        if ($source === 'instagram_native' || $source === 'manual_order') {
            return $proposed;
        }

        if ($proposed === 'none') {
            return in_array($current, ['none', 'new'], true)
                ? 'new'
                : $current;
        }

        if ($current === 'order_placed') {
            return $proposed === 'cancelled'
                && $signal->explicit_cancellation
                && $signal->sales_confidence === 'high'
                    ? 'cancelled'
                    : 'order_placed';
        }

        if ($current === 'cancelled') {
            return $proposed === 'order_placed'
                && $signal->explicit_order
                && $signal->sales_confidence === 'high'
                    ? 'order_placed'
                    : 'cancelled';
        }

        $rank = [
            'none' => 0,
            'new' => 0,
            'lead' => 1,
            'high_intent' => 2,
            'order_candidate' => 3,
            'order_placed' => 4,
        ];

        if ($proposed === 'cancelled') {
            return 'cancelled';
        }

        return ($rank[$proposed] ?? 0) >= ($rank[$current] ?? 0)
            ? $proposed
            : $current;
    }

    private function conversationQualityScore(
        string $stage,
        SocialConversationSignal $signal,
    ): int {
        $stageScore = match ($stage) {
            'order_placed' => 100,
            'order_candidate' => 86,
            'high_intent' => 74,
            'lead' => 50,
            'cancelled' => 20,
            default => 12,
        };
        $signalScore = is_numeric($signal->commercial_quality_score)
            ? (int) $signal->commercial_quality_score
            : $stageScore;

        return max(0, min(100, max($stageScore, $signalScore)));
    }

    private function qualityBand(int $score): string
    {
        return match (true) {
            $score >= 90 => 'order',
            $score >= 70 => 'high_intent',
            $score >= 50 => 'qualified',
            $score >= 30 => 'engaged',
            default => 'low',
        };
    }

    private function stampMilestone(
        SocialInstagramSalesConversation $conversation,
        string $stage,
        mixed $now,
    ): void {
        if ($stage === 'lead' && ! $conversation->lead_at) {
            $conversation->lead_at = $now;
        }

        if ($stage === 'high_intent') {
            $conversation->lead_at ??= $now;
            $conversation->high_intent_at ??= $now;
        }

        if ($stage === 'order_candidate') {
            $conversation->lead_at ??= $now;
            $conversation->high_intent_at ??= $now;
            $conversation->order_candidate_at ??= $now;
        }

        if ($stage === 'order_placed') {
            $conversation->lead_at ??= $now;
            $conversation->high_intent_at ??= $now;
            $conversation->order_candidate_at ??= $now;
            $conversation->order_placed_at ??= $now;
        }

        if ($stage === 'cancelled') {
            $conversation->cancelled_at ??= $now;
        }
    }
}
