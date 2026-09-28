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

final class PausePaidGrowthMetaExecution
{
    public function pause(
        Tenant $tenant,
        PaidGrowthMetaExecution $execution,
        string $reason,
        int $requestedByUserId,
    ): PaidGrowthMetaExecution {
        $this->assertTenant($tenant, $execution);

        if ($execution->remote_deleted_at !== null
            || $execution->status === 'remote_deleted') {
            throw new RuntimeException(
                'Remote Meta objects were already deleted.',
            );
        }

        $connection = $this->connection($tenant, $execution);
        $audit = [];
        $errors = [];

        foreach ([
            'ad' => $execution->ad_id,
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
                    ->asForm()
                    ->post(
                        $this->graphUrl($execution, (string) $id),
                        ['status' => 'PAUSED'],
                    );

                $success = $response->successful()
                    && ($response->json('success') ?? true) !== false;

                $audit[$label] = [
                    'attempted' => true,
                    'success' => $success,
                    'http_status' => $response->status(),
                ];

                if (! $success) {
                    $errors[$label] = $this->failure($response);
                }
            } catch (Throwable $exception) {
                report($exception);
                $errors[$label] = Str::limit(
                    $exception->getMessage(),
                    1000,
                    '',
                );
                $audit[$label] = [
                    'attempted' => true,
                    'success' => false,
                    'error' => $errors[$label],
                ];
            }
        }

        if ($audit === []
            || collect($audit)->every(
                static fn (array $row): bool =>
                    ($row['attempted'] ?? false) === false
            )) {
            throw new RuntimeException(
                'No remote Meta delivery object exists to pause.',
            );
        }

        $statuses = [];

        foreach ([
            'campaign' => $execution->campaign_id,
            'adset' => $execution->adset_id,
            'ad' => $execution->ad_id,
        ] as $label => $id) {
            if (! filled($id)) {
                continue;
            }

            try {
                $response = $this->http()
                    ->withToken($connection->access_token)
                    ->get(
                        $this->graphUrl($execution, (string) $id),
                        ['fields' => 'id,status,effective_status'],
                    );

                $statuses[$label] = [
                    'id' => (string) $id,
                    'status' => $response->successful()
                        ? strtoupper(trim((string) $response->json('status')))
                        : null,
                    'effective_status' => $response->successful()
                        ? strtoupper(trim((string) $response->json('effective_status')))
                        : null,
                    'http_status' => $response->status(),
                ];

                if (! $response->successful()) {
                    $errors[$label.'_verify'] = $this->failure($response);
                }
            } catch (Throwable $exception) {
                report($exception);
                $errors[$label.'_verify'] = Str::limit(
                    $exception->getMessage(),
                    1000,
                    '',
                );
            }
        }

        $allPaused = collect($statuses)
            ->filter(static fn (array $row): bool =>
                filled($row['id'] ?? null)
            )
            ->every(static fn (array $row): bool =>
                ($row['status'] ?? null) === 'PAUSED'
            );

        $remoteStatus = is_array($execution->remote_status)
            ? $execution->remote_status
            : [];

        $remoteStatus['manual_pause'] = [
            'reason' => Str::limit(trim($reason), 1000, ''),
            'requested_by_user_id' => $requestedByUserId,
            'objects' => $audit,
            'verified_statuses' => $statuses,
            'all_paused' => $allPaused && $errors === [],
            'errors' => $errors,
            'paused_at' => now()->toIso8601String(),
        ];

        $execution->forceFill([
            'status' => $execution->status === 'active'
                ? 'paused'
                : ($execution->status === 'safety_violation'
                    ? 'completed'
                    : $execution->status),
            'remote_status' => $remoteStatus,
            'last_remote_synced_at' => now(),
            'error' => $errors === []
                ? null
                : 'Manual Meta PAUSE did not complete cleanly for every object.',
        ])->save();

        if ($errors !== [] || ! $allPaused) {
            throw new RuntimeException(
                'Some Meta objects could not be confirmed PAUSED.',
            );
        }

        return $execution->refresh();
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
            || ! filled($connection->access_token)
            || ($connection->permissions['ads_management'] ?? null) !== 'granted') {
            throw new RuntimeException(
                'An active Meta connection with ads_management is required for manual PAUSE.',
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
