<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\MetaAdsConnection;
use App\Models\PaidGrowthMetaExecution;
use App\Models\PaidGrowthMetaExecutionSnapshot;
use App\Models\Tenant;
use RuntimeException;
use Throwable;

final class SyncPaidGrowthMetaExecution
{
    public function __construct(
        private readonly MetaAdsWriteService $meta,
        private readonly PausePaidGrowthMetaExecution $pauser,
    ) {}

    public function sync(
        Tenant $tenant,
        PaidGrowthMetaExecution $execution,
    ): PaidGrowthMetaExecutionSnapshot {
        if ((int) $execution->tenant_id !== (int) $tenant->id) {
            throw new RuntimeException(
                'Paid Growth Meta execution does not belong to this tenant.',
            );
        }

        if (! filled($execution->campaign_id)
            || ! filled($execution->adset_id)
            || ! filled($execution->ad_id)) {
            throw new RuntimeException(
                'Remote Meta ids are incomplete; monitoring cannot start yet.',
            );
        }

        $connection = MetaAdsConnection::query()
            ->where('tenant_id', $tenant->id)
            ->first();

        if (! $connection
            || ! is_string($connection->access_token)
            || trim($connection->access_token) === '') {
            throw new RuntimeException(
                'Meta Ads connection token is unavailable for monitoring.',
            );
        }

        $token = $connection->access_token;
        $version = $execution->graph_version;

        $campaign = $this->meta->status(
            $token,
            (string) $execution->campaign_id,
            $version,
        );
        $adset = $this->meta->status(
            $token,
            (string) $execution->adset_id,
            $version,
        );
        $ad = $this->meta->status(
            $token,
            (string) $execution->ad_id,
            $version,
        );

        $insights = [];
        $todayInsights = [];
        $insightsErrors = [];

        try {
            $insights = $this->meta->insights(
                $token,
                (string) $execution->ad_id,
                $version,
                'maximum',
            );
        } catch (Throwable $exception) {
            report($exception);
            $insightsErrors[] = mb_substr(
                $exception->getMessage(),
                0,
                2000,
            );
        }

        try {
            $todayInsights = $this->meta->insights(
                $token,
                (string) $execution->ad_id,
                $version,
                'today',
            );
        } catch (Throwable $exception) {
            report($exception);
            $insightsErrors[] = 'Today spend: '.mb_substr(
                $exception->getMessage(),
                0,
                1800,
            );
        }

        $actions = $this->actionMap($insights['actions'] ?? []);
        $values = $this->actionMap($insights['action_values'] ?? []);

        $spend = $this->number($insights['spend'] ?? null);
        $purchaseActions = $this->matchingActionTotal(
            $actions,
            ['purchase'],
        );
        $purchaseValue = $this->matchingActionTotal(
            $values,
            ['purchase'],
        );
        $messageConversations = $this->matchingActionTotal(
            $actions,
            [
                'messaging_conversation_started',
                'messaging_first_reply',
            ],
        );
        $leadActions = $this->matchingActionTotal(
            $actions,
            ['lead'],
        );

        $todaySpend = $this->number($todayInsights['spend'] ?? null);
        $package = $execution->package()->first();
        $dailyGuardrail = is_numeric($package?->daily_budget_major)
            ? round((float) $package->daily_budget_major, 4)
            : null;
        $isActive = in_array('ACTIVE', [
            $campaign['status'] ?? null,
            $adset['status'] ?? null,
            $ad['status'] ?? null,
        ], true);
        $guardrailReached = $dailyGuardrail !== null
            && $dailyGuardrail > 0
            && $todaySpend >= $dailyGuardrail;
        $autoPauseTriggered = false;

        if ($guardrailReached && $isActive) {
            $this->pauser->pause(
                $tenant,
                $execution,
                sprintf(
                    'Automatic daily spend guardrail reached: %.4f %s >= %.4f %s.',
                    $todaySpend,
                    strtoupper((string) ($todayInsights['account_currency']
                        ?? $insights['account_currency']
                        ?? $package?->currency
                        ?? '')),
                    $dailyGuardrail,
                    strtoupper((string) ($package?->currency ?? '')),
                ),
            );

            $autoPauseTriggered = true;

            $campaign = $this->meta->status(
                $token,
                (string) $execution->campaign_id,
                $version,
            );
            $adset = $this->meta->status(
                $token,
                (string) $execution->adset_id,
                $version,
            );
            $ad = $this->meta->status(
                $token,
                (string) $execution->ad_id,
                $version,
            );
        }

        $derived = [
            'purchase_actions' => $purchaseActions,
            'purchase_value' => $purchaseValue,
            'message_conversations' => $messageConversations,
            'lead_actions' => $leadActions,
            'cost_per_purchase_action' => $purchaseActions > 0
                ? round($spend / $purchaseActions, 4)
                : null,
            'cost_per_message_conversation' => $messageConversations > 0
                ? round($spend / $messageConversations, 4)
                : null,
            'cost_per_lead_action' => $leadActions > 0
                ? round($spend / $leadActions, 4)
                : null,
            'reported_roas' => $spend > 0 && $purchaseValue > 0
                ? round($purchaseValue / $spend, 4)
                : null,
            'today_spend' => $todaySpend,
            'daily_budget_guardrail' => $dailyGuardrail,
            'daily_guardrail_reached' => $guardrailReached,
            'automatic_pause_triggered' => $autoPauseTriggered,
        ];

        $snapshot = PaidGrowthMetaExecutionSnapshot::query()->create([
            'tenant_id' => $tenant->id,
            'paid_growth_meta_execution_id' => $execution->id,
            'campaign_status' => $campaign['status'],
            'campaign_effective_status' => $campaign['effective_status'],
            'adset_status' => $adset['status'],
            'adset_effective_status' => $adset['effective_status'],
            'ad_status' => $ad['status'],
            'ad_effective_status' => $ad['effective_status'],
            'account_currency' => filled(
                $insights['account_currency']
                ?? $todayInsights['account_currency']
                ?? null
            )
                ? strtoupper((string) (
                    $insights['account_currency']
                    ?? $todayInsights['account_currency']
                ))
                : null,
            'spend' => $spend,
            'impressions' => max(0, (int) ($insights['impressions'] ?? 0)),
            'clicks' => max(0, (int) ($insights['clicks'] ?? 0)),
            'reach' => max(0, (int) ($insights['reach'] ?? 0)),
            'frequency' => is_numeric($insights['frequency'] ?? null)
                ? (float) $insights['frequency']
                : null,
            'actions' => $actions,
            'action_values' => $values,
            'derived_metrics' => $derived,
            'raw_insights' => [
                'lifetime' => $insights,
                'today' => $todayInsights,
            ],
            'insights_error' => $insightsErrors !== []
                ? implode(' | ', $insightsErrors)
                : null,
            'observed_at' => now(),
        ]);

        $execution->forceFill([
            'remote_statuses' => [
                'campaign' => [
                    ...$campaign,
                    'emergency_pause_applied' => false,
                ],
                'adset' => [
                    ...$adset,
                    'emergency_pause_applied' => false,
                ],
                'ad' => [
                    ...$ad,
                    'emergency_pause_applied' => false,
                ],
            ],
        ])->save();

        return $snapshot;
    }

    /** @return array<string,float> */
    private function actionMap(mixed $rows): array
    {
        if (! is_array($rows)) {
            return [];
        }

        $result = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $type = trim((string) ($row['action_type'] ?? ''));
            $value = $this->number($row['value'] ?? null);

            if ($type === '') {
                continue;
            }

            $result[$type] = round(
                (float) ($result[$type] ?? 0.0) + $value,
                4,
            );
        }

        return $result;
    }

    /** @param array<string,float> $actions */
    private function matchingActionTotal(
        array $actions,
        array $needles,
    ): float {
        $total = 0.0;

        foreach ($actions as $type => $value) {
            foreach ($needles as $needle) {
                if (str_contains(mb_strtolower($type), $needle)) {
                    $total += (float) $value;
                    break;
                }
            }
        }

        return round($total, 4);
    }

    private function number(mixed $value): float
    {
        return is_numeric($value)
            ? round((float) $value, 4)
            : 0.0;
    }
}
