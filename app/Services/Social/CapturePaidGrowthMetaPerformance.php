<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\MetaAdsConnection;
use App\Models\PaidGrowthMetaExecution;
use App\Models\PaidGrowthMetaPerformanceSnapshot;
use App\Models\Tenant;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

final class CapturePaidGrowthMetaPerformance
{
    public function capture(
        Tenant $tenant,
        PaidGrowthMetaExecution $execution,
    ): PaidGrowthMetaPerformanceSnapshot {
        $this->assertTenant($tenant, $execution);

        if (! filled($execution->campaign_id)
            || ! filled($execution->adset_id)
            || ! filled($execution->ad_id)) {
            throw new RuntimeException(
                'Remote Meta campaign, ad set and ad ids are required before performance monitoring.',
            );
        }

        if ($execution->remote_deleted_at !== null
            || $execution->status === 'remote_deleted') {
            throw new RuntimeException(
                'Remote Meta objects were deleted; performance monitoring is unavailable.',
            );
        }

        $connection = $this->connection($tenant, $execution);

        $campaign = $this->status(
            $connection->access_token,
            $execution,
            (string) $execution->campaign_id,
        );
        $adset = $this->status(
            $connection->access_token,
            $execution,
            (string) $execution->adset_id,
        );
        $ad = $this->status(
            $connection->access_token,
            $execution,
            (string) $execution->ad_id,
        );

        $insights = [];
        $insightsError = null;

        try {
            $insights = $this->insights(
                $connection->access_token,
                $execution,
                (string) $execution->ad_id,
            );
        } catch (Throwable $exception) {
            report($exception);
            $insightsError = mb_substr(
                $exception->getMessage(),
                0,
                4000,
            );
        }

        $actions = $this->actionMap($insights['actions'] ?? []);
        $values = $this->actionMap($insights['action_values'] ?? []);

        $spend = $this->number($insights['spend'] ?? null);
        $impressions = max(0, (int) ($insights['impressions'] ?? 0));
        $clicks = max(0, (int) ($insights['clicks'] ?? 0));
        $reach = max(0, (int) ($insights['reach'] ?? 0));

        $purchaseActions = $this->preferredActionTotal(
            $actions,
            ['purchase', 'omni_purchase'],
            ['purchase'],
        );
        $purchaseValue = $this->preferredActionTotal(
            $values,
            ['purchase', 'omni_purchase'],
            ['purchase'],
        );
        $messageConversations = $this->preferredActionTotal(
            $actions,
            [
                'messaging_conversation_started',
                'onsite_conversion.messaging_conversation_started_7d',
            ],
            ['messaging_conversation_started', 'messaging_first_reply'],
        );
        $leadActions = $this->preferredActionTotal(
            $actions,
            ['lead', 'omni_lead'],
            ['lead'],
        );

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
            'cpc' => $clicks > 0
                ? round($spend / $clicks, 4)
                : null,
            'cpm' => $impressions > 0
                ? round(($spend / $impressions) * 1000, 4)
                : null,
            'ctr_percent' => $impressions > 0
                ? round(($clicks / $impressions) * 100, 4)
                : null,
        ];

        return PaidGrowthMetaPerformanceSnapshot::query()->create([
            'tenant_id' => $tenant->id,
            'paid_growth_meta_execution_id' => $execution->id,
            'campaign_status' => $campaign['status'],
            'campaign_effective_status' => $campaign['effective_status'],
            'adset_status' => $adset['status'],
            'adset_effective_status' => $adset['effective_status'],
            'ad_status' => $ad['status'],
            'ad_effective_status' => $ad['effective_status'],
            'account_currency' => filled($insights['account_currency'] ?? null)
                ? strtoupper(trim((string) $insights['account_currency']))
                : null,
            'spend' => $spend,
            'impressions' => $impressions,
            'clicks' => $clicks,
            'reach' => $reach,
            'frequency' => is_numeric($insights['frequency'] ?? null)
                ? round((float) $insights['frequency'], 4)
                : null,
            'actions' => $actions,
            'action_values' => $values,
            'derived_metrics' => $derived,
            'raw_insights' => $insights,
            'insights_error' => $insightsError,
            'observed_at' => now(),
        ]);
    }

    /** @return array{status:?string,effective_status:?string} */
    private function status(
        string $token,
        PaidGrowthMetaExecution $execution,
        string $objectId,
    ): array {
        $response = $this->http()
            ->withToken($token)
            ->get(
                $this->graphUrl($execution, $objectId),
                ['fields' => 'status,effective_status'],
            );

        if (! $response->successful()) {
            throw new RuntimeException(
                'Meta status sync failed'.$this->failure($response).'.',
            );
        }

        return [
            'status' => filled($response->json('status'))
                ? strtoupper(trim((string) $response->json('status')))
                : null,
            'effective_status' => filled($response->json('effective_status'))
                ? strtoupper(trim((string) $response->json('effective_status')))
                : null,
        ];
    }

    /** @return array<string,mixed> */
    private function insights(
        string $token,
        PaidGrowthMetaExecution $execution,
        string $adId,
    ): array {
        $response = $this->http()
            ->withToken($token)
            ->get(
                $this->graphUrl($execution, $adId.'/insights'),
                [
                    'fields' => implode(',', [
                        'ad_id',
                        'date_start',
                        'date_stop',
                        'account_currency',
                        'spend',
                        'impressions',
                        'clicks',
                        'reach',
                        'frequency',
                        'actions',
                        'action_values',
                        'outbound_clicks',
                    ]),
                    'action_report_time' => 'conversion',
                    'date_preset' => 'maximum',
                    'time_increment' => 'all_days',
                ],
            );

        if (! $response->successful()) {
            throw new RuntimeException(
                'Meta ad insights sync failed'.$this->failure($response).'.',
            );
        }

        $data = $response->json('data', []);

        if (! is_array($data) || $data === []) {
            return [
                'ad_id' => $adId,
                'spend' => '0',
                'impressions' => '0',
                'clicks' => '0',
                'reach' => '0',
                'frequency' => null,
                'actions' => [],
                'action_values' => [],
                'outbound_clicks' => [],
            ];
        }

        $row = $data[0] ?? [];

        return is_array($row) ? $row : [];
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

            if ($type === '') {
                continue;
            }

            $result[$type] = $this->number($row['value'] ?? null);
        }

        return $result;
    }

    /**
     * Prefer known canonical action types. If none exist, use the largest
     * matching reported action to avoid double-counting overlapping Meta rows.
     *
     * @param array<string,float> $actions
     * @param list<string> $preferred
     * @param list<string> $contains
     */
    private function preferredActionTotal(
        array $actions,
        array $preferred,
        array $contains,
    ): float {
        foreach ($preferred as $type) {
            if (array_key_exists($type, $actions)) {
                return round((float) $actions[$type], 4);
            }
        }

        $matches = [];

        foreach ($actions as $type => $value) {
            $normalized = mb_strtolower($type);

            foreach ($contains as $needle) {
                if (str_contains($normalized, mb_strtolower($needle))) {
                    $matches[] = (float) $value;
                    break;
                }
            }
        }

        return $matches === []
            ? 0.0
            : round(max($matches), 4);
    }

    private function number(mixed $value): float
    {
        return is_numeric($value)
            ? round((float) $value, 4)
            : 0.0;
    }

    private function assertTenant(
        Tenant $tenant,
        PaidGrowthMetaExecution $execution,
    ): void {
        if ((int) $execution->tenant_id !== (int) $tenant->id) {
            throw new RuntimeException(
                'Meta execution does not belong to this tenant.',
            );
        }
    }

    private function connection(
        Tenant $tenant,
        PaidGrowthMetaExecution $execution,
    ): MetaAdsConnection {
        $connection = MetaAdsConnection::query()
            ->where('tenant_id', $tenant->id)
            ->first();

        if (! $connection
            || $connection->status !== 'active'
            || ! filled($connection->access_token)) {
            throw new RuntimeException(
                'An active Meta Ads connection is required for performance monitoring.',
            );
        }

        $adsRead = ($connection->permissions['ads_read'] ?? null) === 'granted';
        $adsManagement = ($connection->permissions['ads_management'] ?? null) === 'granted';

        if (! $adsRead && ! $adsManagement) {
            throw new RuntimeException(
                'Meta ads_read or ads_management permission is required for performance monitoring.',
            );
        }

        $accountVisible = collect($connection->available_ad_accounts ?? [])
            ->contains(static fn ($row): bool =>
                is_array($row)
                && (string) ($row['id'] ?? '')
                    === (string) $execution->ad_account_id
            );

        if (! $accountVisible
            && (string) $connection->selected_ad_account_id
                !== (string) $execution->ad_account_id) {
            throw new RuntimeException(
                'The execution ad account is no longer visible to the connected Meta user.',
            );
        }

        return $connection;
    }

    private function graphUrl(
        PaidGrowthMetaExecution $execution,
        string $path,
    ): string {
        $base = rtrim(
            (string) config(
                'social.meta_ads.graph_base_url',
                'https://graph.facebook.com',
            ),
            '/',
        );
        $version = trim(
            (string) ($execution->graph_version
                ?: config('social.meta_ads.graph_version', 'v24.0')),
            '/',
        );

        return $base.'/'.$version.'/'.ltrim($path, '/');
    }

    private function http(): PendingRequest
    {
        return Http::acceptJson()
            ->connectTimeout(10)
            ->timeout(90)
            ->retry(1, 500, throw: false);
    }

    private function failure(Response $response): string
    {
        $parts = array_values(array_filter([
            $response->json('error.code'),
            $response->json('error.error_subcode'),
            is_string($response->json('error.message'))
                ? mb_substr((string) $response->json('error.message'), 0, 500)
                : null,
        ], static fn ($value): bool =>
            is_string($value) || is_int($value)
        ));

        return ' (HTTP '.$response->status()
            .($parts !== []
                ? ' / '.implode(' / ', array_map('strval', $parts))
                : '')
            .')';
    }
}
