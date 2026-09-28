<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\MetaAdsConnection;
use App\Models\PaidGrowthMetaExecution;
use App\Models\Tenant;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class PausePaidGrowthMetaExecution
{
    public function __construct(
        private readonly MetaAdsWriteService $meta,
    ) {}

    public function pause(
        Tenant $tenant,
        PaidGrowthMetaExecution $execution,
        string $reason,
    ): PaidGrowthMetaExecution {
        if ((int) $execution->tenant_id !== (int) $tenant->id) {
            throw new RuntimeException(
                'Paid Growth Meta execution does not belong to this tenant.',
            );
        }

        $connection = MetaAdsConnection::query()
            ->where('tenant_id', $tenant->id)
            ->first();

        if (! $connection
            || ! is_string($connection->access_token)
            || trim($connection->access_token) === '') {
            throw new RuntimeException(
                'Meta Ads connection token is unavailable for PAUSE.',
            );
        }

        $token = $connection->access_token;
        $version = $execution->graph_version;
        $paused = [];
        $errors = [];

        foreach ([
            'ad' => $execution->ad_id,
            'adset' => $execution->adset_id,
            'campaign' => $execution->campaign_id,
        ] as $label => $id) {
            if (! filled($id)) {
                continue;
            }

            try {
                $this->meta->pauseObject(
                    $token,
                    (string) $id,
                    $version,
                );
                $paused[$label] = (string) $id;
            } catch (Throwable $exception) {
                report($exception);
                $errors[$label] = Str::limit(
                    $exception->getMessage(),
                    1000,
                    '',
                );
            }
        }

        if ($paused === []) {
            throw new RuntimeException(
                'No remote Meta object could be paused.',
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
                $status = $this->meta->status(
                    $token,
                    (string) $id,
                    $version,
                );
                $statuses[$label] = [
                    ...$status,
                    'emergency_pause_applied' => true,
                ];
            } catch (Throwable $exception) {
                report($exception);
                $statuses[$label] = [
                    'status' => null,
                    'effective_status' => null,
                    'emergency_pause_applied' => true,
                    'status_error' => Str::limit(
                        $exception->getMessage(),
                        1000,
                        '',
                    ),
                ];
            }
        }

        $result = is_array($execution->result)
            ? $execution->result
            : [];

        $result['last_manual_pause'] = [
            'reason' => Str::limit(trim($reason), 1000, ''),
            'paused_objects' => $paused,
            'pause_errors' => $errors,
            'paused_at' => now()->toIso8601String(),
        ];
        $result['activation_allowed'] = false;
        $result['real_money_execution_allowed'] = false;

        $execution->forceFill([
            'remote_statuses' => $statuses,
            'result' => $result,
        ])->save();

        if ($errors !== []) {
            throw new RuntimeException(
                'Some Meta objects could not be paused: '
                .implode(', ', array_keys($errors)).'.',
            );
        }

        return $execution->refresh();
    }
}
