<?php
declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\SocialConnection;
use App\Services\Social\ReconcileInstagramConversations;
use Illuminate\Console\Command;
use Throwable;

final class ReconcileInstagramConversationsCommand extends Command
{
    protected $signature = 'social:reconcile-conversations
        {--tenant= : Optional tenant id}
        {--limit=100 : Maximum new inbound events per connection}';

    protected $description = 'Recover Instagram comments and DMs that may have been missed by webhooks.';

    public function handle(ReconcileInstagramConversations $service): int
    {
        $query = SocialConnection::query()
            ->with(['tenant.settings'])
            ->where('platform', 'instagram')
            ->where('status', 'active');

        if ($this->option('tenant') !== null) {
            $query->where('tenant_id', (int) $this->option('tenant'));
        }

        $connections = $query->get();
        $totals = [
            'connections' => 0,
            'comments_fetched' => 0,
            'dms_fetched' => 0,
            'created' => 0,
            'duplicates' => 0,
            'comment_errors' => 0,
            'dm_errors' => 0,
        ];

        foreach ($connections as $connection) {
            $settings = $connection->tenant?->settings;

            if (! $settings
                || $settings->conversation_intelligence_enabled !== true
                || ! $settings->agentEnabled('conversation_intelligence')) {
                continue;
            }

            $totals['connections']++;

            try {
                $result = $service->reconcile(
                    $connection,
                    (int) $this->option('limit'),
                );

                foreach ($result as $key => $value) {
                    $totals[$key] += $value;
                }

                $partialErrors = [];
                if (($result['comment_errors'] ?? 0) > 0) {
                    $partialErrors[] = 'comment_errors='.$result['comment_errors'];
                }
                if (($result['dm_errors'] ?? 0) > 0) {
                    $partialErrors[] = 'dm_errors='.$result['dm_errors'];
                }

                $connection->forceFill([
                    'last_conversation_reconciled_at' => now(),
                    'conversation_reconcile_stats' => $result,
                    'conversation_reconcile_error' => $partialErrors !== []
                        ? implode(' ', $partialErrors)
                        : null,
                ])->save();
            } catch (Throwable $exception) {
                report($exception);

                $connection->forceFill([
                    'last_conversation_reconciled_at' => now(),
                    'conversation_reconcile_error' => mb_substr(
                        $exception->getMessage(),
                        0,
                        1200,
                    ),
                ])->save();
                $this->warn(
                    'Tenant '.$connection->tenant_id.
                    ' / connection '.$connection->id.
                    ': '.mb_substr($exception->getMessage(), 0, 300),
                );
            }
        }

        $this->info(
            'Conversation reconciliation: '.
            collect($totals)
                ->map(fn ($value, $key) => $key.'='.$value)
                ->implode(' '),
        );

        return self::SUCCESS;
    }
}
