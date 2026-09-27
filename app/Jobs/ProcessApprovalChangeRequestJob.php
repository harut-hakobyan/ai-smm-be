<?php
declare(strict_types=1);

namespace App\Jobs;

use App\Models\SocialContentApprovalEvent;
use App\Models\Tenant;
use App\Services\Social\ProcessApprovalChangeRequest;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

final class ProcessApprovalChangeRequestJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 1100;

    public function __construct(
        public readonly int $tenantId,
        public readonly int $calendarItemId,
        public readonly int $approvalEventId,
    ) {}

    public function middleware(): array
    {
        return [
            (new WithoutOverlapping(
                'approval-change-request-'.$this->tenantId.'-'.$this->calendarItemId,
            ))->expireAfter(1200),
        ];
    }

    public function handle(ProcessApprovalChangeRequest $processor): void
    {
        $tenant = Tenant::query()->find($this->tenantId);
        $event = SocialContentApprovalEvent::query()
            ->where('tenant_id', $this->tenantId)
            ->where('calendar_item_id', $this->calendarItemId)
            ->whereKey($this->approvalEventId)
            ->where('action', 'changes_requested')
            ->first();

        if (! $tenant || ! $event) {
            return;
        }

        $processor->process($tenant, $event);
    }
}
