<?php
declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\SocialInboundEvent;
use App\Models\Tenant;
use App\Services\Social\SendInstagramReply;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ConversationReplyController extends Controller
{
    public function send(
        Request $request,
        Tenant $tenant,
        SocialInboundEvent $inboundEvent,
        SendInstagramReply $sender,
    ): JsonResponse {
        $membership = $request->user()
            ->tenants()
            ->whereKey($tenant->id)
            ->first();

        abort_unless(
            in_array($membership?->pivot?->role, ['owner', 'admin'], true),
            403,
        );

        abort_unless((int) $inboundEvent->tenant_id === (int) $tenant->id, 404);

        $validated = $request->validate([
            'body' => ['required', 'string', 'max:1000'],
        ]);

        $send = $sender->send(
            $tenant,
            $inboundEvent,
            $request->user(),
            (string) $validated['body'],
        );

        return response()->json([
            'data' => [
                'id' => $send->id,
                'status' => $send->status,
                'channel' => $send->channel,
                'body' => $send->body_snapshot,
                'attempt_count' => $send->attempt_count,
                'external_reply_id' => $send->external_reply_id,
                'last_error' => $send->last_error,
                'sent_at' => $send->sent_at?->toIso8601String(),
            ],
        ]);
    }
}
