<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\MetaAdsConnection;
use App\Models\PaidGrowthMetaExecution;
use App\Models\Tenant;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class MonitorPaidGrowthMetaPausedExecution
{
    public function sync(
        Tenant $tenant,
        PaidGrowthMetaExecution $execution,
    ): PaidGrowthMetaExecution {
        if (config(
            'social.openai.paid_growth.paused_safety_monitor_enabled',
            true,
        ) !== true) {
            throw new RuntimeException(
                'Meta PAUSED safety monitor is disabled.',
            );
        }

        $this->assertTenant($tenant, $execution);

        if ($execution->status === 'active') {
            throw new RuntimeException(
                'PAUSED safety sync is not applied to an intentionally active execution. Use performance sync or Pause now.',
            );
        }

        if ($execution->remote_deleted_at !== null
            || $execution->status === 'remote_deleted') {
            return $execution;
        }

        $connection = $this->connection($tenant, $execution);
        $before = $this->readStatuses($connection, $execution);
        $violations = $this->unsafeDeliveryObjects($before);
        $repause = [];

        if ($violations !== []) {
            foreach ($violations as $label => $row) {
                $id = $row['id'] ?? null;

                if (! is_string($id) || trim($id) === '') {
                    continue;
                }

                $repause[$label] = $this->pauseObject(
                    $connection->access_token,
                    $execution,
                    $id,
                );
            }
        }

        $after = $violations !== []
            ? $this->readStatuses($connection, $execution)
            : $before;

        $remainingUnsafe = $this->unsafeDeliveryObjects($after);
        $status = $remainingUnsafe !== []
            ? 'safety_violation'
            : (
                $execution->status === 'safety_violation'
                    ? 'completed'
                    : $execution->status
            );

        $execution->forceFill([
            'status' => $status,
            'remote_status' => [
                'before' => $before,
                'violations' => array_keys($violations),
                'auto_repause' => $repause,
                'after' => $after,
                'safe_after_sync' => $remainingUnsafe === [],
                'synced_at' => now()->toIso8601String(),
            ],
            'last_remote_synced_at' => now(),
            'safety_violation_at' => $violations !== []
                ? ($execution->safety_violation_at ?? now())
                : $execution->safety_violation_at,
            'error' => $remainingUnsafe !== []
                ? 'Meta PAUSED safety monitor found delivery objects that could not be confirmed PAUSED.'
                : $execution->error,
        ])->save();

        return $execution->refresh();
    }

    public function emergencyDelete(
        Tenant $tenant,
        PaidGrowthMetaExecution $execution,
        int $requestedByUserId,
    ): PaidGrowthMetaExecution {
        $this->assertTenant($tenant, $execution);

        if ($execution->remote_deleted_at !== null
            || $execution->status === 'remote_deleted') {
            return $execution;
        }

        $connection = $this->connection($tenant, $execution);

        $audit = [];

        foreach ([
            'ad' => $execution->ad_id,
            'creative' => $execution->creative_id,
            'adset' => $execution->adset_id,
            'campaign' => $execution->campaign_id,
        ] as $label => $id) {
            if (! filled($id)) {
                $audit[$label] = [
                    'attempted' => false,
                    'success' => true,
                    'reason' => 'not_created',
                ];
                continue;
            }

            try {
                $response = $this->http()
                    ->withToken($connection->access_token)
                    ->delete(
                        $this->graphUrl(
                            $execution,
                            (string) $id,
                        ),
                    );

                $success = $response->successful()
                    && ($response->json('success') ?? true) !== false;

                $audit[$label] = [
                    'attempted' => true,
                    'success' => $success,
                    'http_status' => $response->status(),
                    'response' => $this->safeResponse($response),
                ];
            } catch (Throwable $exception) {
                $audit[$label] = [
                    'attempted' => true,
                    'success' => false,
                    'error' => Str::limit(
                        $exception->getMessage(),
                        1000,
                        '',
                    ),
                ];
            }
        }

        $success = collect($audit)
            ->every(static fn (array $row): bool =>
                ($row['success'] ?? false) === true
            );

        $execution->forceFill([
            'status' => $success
                ? 'remote_deleted'
                : 'remote_delete_failed',
            'remote_delete_requested_by_user_id' => $requestedByUserId,
            'remote_deleted_at' => $success ? now() : null,
            'remote_delete_audit' => [
                'objects' => $audit,
                'success' => $success,
                'requested_by_user_id' => $requestedByUserId,
                'attempted_at' => now()->toIso8601String(),
            ],
            'last_remote_synced_at' => now(),
            'error' => $success
                ? null
                : 'Emergency remote deletion did not succeed for every known Meta object.',
        ])->save();

        return $execution->refresh();
    }

    /**
     * @return array<string,array<string,mixed>>
     */
    private function readStatuses(
        MetaAdsConnection $connection,
        PaidGrowthMetaExecution $execution,
    ): array {
        $rows = [];

        foreach ([
            'campaign' => $execution->campaign_id,
            'adset' => $execution->adset_id,
            'ad' => $execution->ad_id,
        ] as $label => $id) {
            if (! filled($id)) {
                $rows[$label] = [
                    'id' => null,
                    'exists' => false,
                    'status' => null,
                    'effective_status' => null,
                    'reason' => 'not_created',
                ];
                continue;
            }

            $response = $this->http()
                ->withToken($connection->access_token)
                ->get(
                    $this->graphUrl($execution, (string) $id),
                    ['fields' => 'id,status,effective_status'],
                );

            if (! $response->successful()) {
                $rows[$label] = [
                    'id' => (string) $id,
                    'exists' => null,
                    'status' => null,
                    'effective_status' => null,
                    'http_status' => $response->status(),
                    'error' => $this->failure($response),
                ];
                continue;
            }

            $rows[$label] = [
                'id' => trim((string) $response->json('id')),
                'exists' => true,
                'status' => strtoupper(
                    trim((string) $response->json('status')),
                ),
                'effective_status' => strtoupper(
                    trim((string) $response->json('effective_status')),
                ),
                'http_status' => $response->status(),
            ];
        }

        return $rows;
    }

    /**
     * @param array<string,array<string,mixed>> $rows
     * @return array<string,array<string,mixed>>
     */
    private function unsafeDeliveryObjects(array $rows): array
    {
        $unsafe = [];

        foreach ($rows as $label => $row) {
            if (($row['exists'] ?? false) !== true) {
                continue;
            }

            $status = strtoupper(trim((string) ($row['status'] ?? '')));

            if ($status !== 'PAUSED') {
                $unsafe[$label] = $row;
            }
        }

        return $unsafe;
    }

    /** @return array<string,mixed> */
    private function pauseObject(
        string $token,
        PaidGrowthMetaExecution $execution,
        string $id,
    ): array {
        $response = $this->http()
            ->withToken($token)
            ->asForm()
            ->post(
                $this->graphUrl($execution, $id),
                ['status' => 'PAUSED'],
            );

        return [
            'success' => $response->successful()
                && ($response->json('success') ?? true) !== false,
            'http_status' => $response->status(),
            'response' => $this->safeResponse($response),
        ];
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
            || ! filled($connection->access_token)
            || ($connection->permissions['ads_management'] ?? null) !== 'granted') {
            throw new RuntimeException(
                'A Meta connection with ads_management is required for execution safety operations.',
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
            ->timeout(60)
            ->retry(1, 500, throw: false);
    }

    /** @return array<string,mixed> */
    private function safeResponse(Response $response): array
    {
        $body = $response->json();

        return [
            'http_status' => $response->status(),
            'body' => is_array($body)
                ? $this->stripSecrets($body)
                : [],
        ];
    }

    /** @return array<string,mixed> */
    private function stripSecrets(array $value): array
    {
        foreach ($value as $key => $item) {
            if (in_array(
                strtolower((string) $key),
                ['access_token', 'token', 'client_secret'],
                true,
            )) {
                $value[$key] = '[redacted]';
                continue;
            }

            if (is_array($item)) {
                $value[$key] = $this->stripSecrets($item);
            }
        }

        return $value;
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

        return 'HTTP '.$response->status()
            .($parts !== []
                ? ' / '.implode(' / ', array_map('strval', $parts))
                : '');
    }
}
