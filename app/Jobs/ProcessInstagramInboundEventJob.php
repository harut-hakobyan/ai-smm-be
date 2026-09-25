<?php
declare(strict_types=1);

namespace App\Jobs;

use App\Models\SocialInboundEvent;
use App\Services\Social\ProcessConversationIntelligence;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Throwable;

final class ProcessInstagramInboundEventJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;
    public int $timeout = 120;

    public function __construct(
        public readonly int $tenantId,
        public readonly int $eventId,
    ) {
    }

    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('instagram-inbound-'.$this->eventId))
                ->expireAfter(180),
        ];
    }

    public function handle(ProcessConversationIntelligence $processor): void
    {
        $event = SocialInboundEvent::query()
            ->where('tenant_id', $this->tenantId)
            ->whereKey($this->eventId)
            ->first();

        if (! $event || in_array($event->processing_status, ['processed', 'ignored', 'disabled'], true)) {
            return;
        }

        $processor->process($event);
    }

    public function failed(?Throwable $exception): void
    {
        SocialInboundEvent::query()
            ->where('tenant_id', $this->tenantId)
            ->whereKey($this->eventId)
            ->whereNotIn('processing_status', ['processed', 'ignored', 'disabled'])
            ->update([
                'processing_status' => 'failed',
                'processing_error' => mb_substr(
                    $exception?->getMessage() ?? 'Inbound conversation processing failed.',
                    0,
                    2000,
                ),
                'processed_at' => now(),
            ]);
    }
}
