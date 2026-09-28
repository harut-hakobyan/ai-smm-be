<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\MetaAdsConnection;
use App\Models\PaidGrowthMetaActivationEvent;
use App\Models\PaidGrowthMetaExecution;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class ActivatePaidGrowthMetaExecution
{
    public const CONFIRMATION_PHRASE = 'ACTIVATE PAID ADS';

    public function __construct(
        private readonly CapturePaidGrowthMetaPerformance $capture,
    ) {}

    /**
     * @param array{
     *   confirmation:string,
     *   execution_uuid:string,
     *   daily_budget:float|int|string,
     *   currency:string
     * } $confirmation
     */
    public function activate(
        Tenant $tenant,
        PaidGrowthMetaExecution $execution,
        User $user,
        array $confirmation,
    ): PaidGrowthMetaActivationEvent {
        if (config(
            'social.openai.paid_growth.activation_enabled',
            false,
        ) !== true) {
            throw new RuntimeException(
                'Paid Growth activation is disabled by the server safety flag.',
            );
        }

        $this->assertTenant($tenant, $execution);

        $alreadyActivated = PaidGrowthMetaActivationEvent::query()
            ->where('tenant_id', $tenant->id)
            ->where(
                'paid_growth_meta_execution_id',
                $execution->id,
            )
            ->where('status', 'activated')
            ->exists();

        if ($alreadyActivated) {
            throw new RuntimeException(
                'This Meta execution was already activated once. Reactivation is intentionally unsupported.',
            );
        }

        if (! in_array($execution->status, ['completed', 'paused'], true)
            || ! filled($execution->campaign_id)
            || ! filled($execution->adset_id)
            || ! filled($execution->ad_id)
            || $execution->remote_deleted_at !== null) {
            throw new RuntimeException(
                'Only a fully-created, non-deleted PAUSED Meta execution can be activated.',
            );
        }

        if (($confirmation['confirmation'] ?? '')
            !== self::CONFIRMATION_PHRASE) {
            throw new RuntimeException(
                'Activation confirmation phrase is invalid.',
            );
        }

        if (! hash_equals(
            (string) $execution->uuid,
            trim((string) ($confirmation['execution_uuid'] ?? '')),
        )) {
            throw new RuntimeException(
                'Activation execution confirmation does not match this Meta execution.',
            );
        }

        $package = $execution->package()->firstOrFail();

        if ($package->status !== 'approved'
            || $package->approved_at === null) {
            throw new RuntimeException(
                'The final execution package is no longer approved.',
            );
        }

        if ($package->expires_at?->isPast()) {
            throw new RuntimeException(
                'The approved execution package expired. Build and approve a fresh version before activation.',
            );
        }

        $approvedBudget = is_numeric($package->daily_budget_major)
            ? round((float) $package->daily_budget_major, 2)
            : null;
        $confirmedBudget = is_numeric(
            $confirmation['daily_budget'] ?? null,
        )
            ? round((float) $confirmation['daily_budget'], 2)
            : null;

        if ($approvedBudget === null
            || $confirmedBudget === null
            || abs($approvedBudget - $confirmedBudget) > 0.001) {
            throw new RuntimeException(
                'Activation budget confirmation does not match the approved package.',
            );
        }

        $approvedCurrency = strtoupper(
            trim((string) $package->currency),
        );
        $confirmedCurrency = strtoupper(
            trim((string) ($confirmation['currency'] ?? '')),
        );

        if ($approvedCurrency === ''
            || $confirmedCurrency !== $approvedCurrency) {
            throw new RuntimeException(
                'Activation currency confirmation does not match the approved package.',
            );
        }

        $connection = $this->connection(
            $tenant,
            $execution,
        );
        $this->assertConnectionMatchesPackage(
            $connection,
            $package,
        );

        // Fresh click-time snapshot: configured/effective statuses + current
        // lifetime spend/actions. This is the activation preflight source.
        $snapshot = $this->capture->capture(
            $tenant,
            $execution,
        );

        foreach ([
            'campaign' => $snapshot->campaign_status,
            'ad set' => $snapshot->adset_status,
            'ad' => $snapshot->ad_status,
        ] as $label => $status) {
            if ($status !== 'PAUSED') {
                throw new RuntimeException(
                    'Activation preflight requires '.$label
                    .' configured status PAUSED.',
                );
            }
        }

        if ((float) $snapshot->spend > 0.0001) {
            throw new RuntimeException(
                'First activation requires zero previously reported spend for this ad.',
            );
        }

        if (filled($snapshot->account_currency)
            && strtoupper((string) $snapshot->account_currency)
                !== $approvedCurrency) {
            throw new RuntimeException(
                'Meta insights currency does not match the approved execution package.',
            );
        }

        $event = PaidGrowthMetaActivationEvent::query()->create([
            'tenant_id' => $tenant->id,
            'paid_growth_meta_execution_id' => $execution->id,
            'requested_by_user_id' => $user->id,
            'status' => 'requested',
            'confirmation_snapshot' => [
                'confirmation_phrase' => self::CONFIRMATION_PHRASE,
                'execution_uuid' => $execution->uuid,
                'daily_budget' => $approvedBudget,
                'currency' => $approvedCurrency,
                'confirmed_at' => now()->toIso8601String(),
            ],
            'preflight_snapshot' => [
                'performance_snapshot_id' => $snapshot->id,
                'observed_at' => $snapshot->observed_at?->toIso8601String(),
                'campaign_status' => $snapshot->campaign_status,
                'campaign_effective_status' => $snapshot->campaign_effective_status,
                'adset_status' => $snapshot->adset_status,
                'adset_effective_status' => $snapshot->adset_effective_status,
                'ad_status' => $snapshot->ad_status,
                'ad_effective_status' => $snapshot->ad_effective_status,
                'reported_spend' => (float) $snapshot->spend,
                'approved_daily_budget' => $approvedBudget,
                'currency' => $approvedCurrency,
                'ad_account_id' => $package->ad_account_id,
                'page_id' => $package->page_id,
                'instagram_actor_id' => $package->instagram_actor_id,
                'pixel_id' => $package->pixel_id,
            ],
        ]);

        $previousExecutionStatus = $execution->status;

        try {
            $this->setStatus(
                $connection->access_token,
                $execution,
                (string) $execution->campaign_id,
                'ACTIVE',
            );
            $this->setStatus(
                $connection->access_token,
                $execution,
                (string) $execution->adset_id,
                'ACTIVE',
            );
            $this->setStatus(
                $connection->access_token,
                $execution,
                (string) $execution->ad_id,
                'ACTIVE',
            );

            $statuses = $this->readStatuses(
                $connection->access_token,
                $execution,
            );

            foreach ($statuses as $label => $status) {
                if (($status['status'] ?? null) !== 'ACTIVE') {
                    throw new RuntimeException(
                        'Meta '.$label
                        .' did not confirm configured status ACTIVE.',
                    );
                }
            }

            $event->forceFill([
                'status' => 'activated',
                'remote_statuses' => $statuses,
                'result' => [
                    'activated' => true,
                    'automatic_agent_activation' => false,
                    'human_confirmation_required' => true,
                    'daily_budget' => $approvedBudget,
                    'currency' => $approvedCurrency,
                ],
                'activated_at' => now(),
                'error' => null,
            ])->save();

            $remoteStatus = is_array($execution->remote_status)
                ? $execution->remote_status
                : [];
            $remoteStatus['activation'] = [
                'event_uuid' => $event->uuid,
                'requested_by_user_id' => $user->id,
                'activated_at' => $event->activated_at?->toIso8601String(),
                'statuses' => $statuses,
                'daily_budget' => $approvedBudget,
                'currency' => $approvedCurrency,
                'human_confirmation_required' => true,
                'automatic_agent_activation' => false,
            ];

            $execution->forceFill([
                'status' => 'active',
                'remote_status' => $remoteStatus,
                'last_remote_synced_at' => now(),
                'error' => null,
            ])->save();

            return $event
                ->refresh()
                ->load('requestedBy:id,name');
        } catch (Throwable $exception) {
            $rollback = $this->rollbackToPaused(
                $connection->access_token,
                $execution,
            );

            $rolledBack = ($rollback['all_paused'] ?? false) === true;

            $event->forceFill([
                'status' => $rolledBack
                    ? 'rolled_back'
                    : 'failed',
                'remote_statuses' => $rollback['statuses'] ?? [],
                'result' => [
                    'activated' => false,
                    'rollback_attempted' => true,
                    'rollback_all_paused' => $rolledBack,
                    'rollback_errors' => $rollback['errors'] ?? [],
                    'automatic_agent_activation' => false,
                ],
                'error' => Str::limit(
                    $exception->getMessage(),
                    4000,
                    '',
                ),
                'rolled_back_at' => $rolledBack ? now() : null,
            ])->save();

            $execution->forceFill([
                'status' => $previousExecutionStatus,
                'last_remote_synced_at' => now(),
                'error' => $rolledBack
                    ? null
                    : 'Activation failed and remote PAUSED rollback was incomplete.',
            ])->save();

            throw new RuntimeException(
                'Activation failed and PAUSE rollback was attempted: '
                .$exception->getMessage(),
            );
        }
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
            || ($connection->permissions['ads_management'] ?? null)
                !== 'granted') {
            throw new RuntimeException(
                'A current Meta Ads connection with ads_management is required for activation.',
            );
        }

        $accountVisible = collect(
            $connection->available_ad_accounts ?? [],
        )->contains(static fn ($row): bool =>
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

    private function assertConnectionMatchesPackage(
        MetaAdsConnection $connection,
        $package,
    ): void {
        foreach ([
            'ad account' => [
                $connection->selected_ad_account_id,
                $package->ad_account_id,
            ],
            'Page' => [
                $connection->selected_page_id,
                $package->page_id,
            ],
            'Instagram actor' => [
                $connection->selected_instagram_actor_id,
                $package->instagram_actor_id,
            ],
            'Pixel' => [
                $connection->selected_pixel_id,
                $package->pixel_id,
            ],
        ] as $label => [$current, $approved]) {
            if (! filled($approved)) {
                continue;
            }

            if ((string) $current !== (string) $approved) {
                throw new RuntimeException(
                    'Meta '.$label
                    .' changed after package approval. Build and approve a fresh package.',
                );
            }
        }

        if (strtoupper(
            (string) $connection->selected_ad_account_currency,
        ) !== strtoupper((string) $package->currency)) {
            throw new RuntimeException(
                'Meta ad account currency changed after package approval.',
            );
        }
    }

    private function setStatus(
        string $token,
        PaidGrowthMetaExecution $execution,
        string $objectId,
        string $status,
    ): void {
        $response = $this->http()
            ->withToken($token)
            ->asForm()
            ->post(
                $this->graphUrl($execution, $objectId),
                ['status' => $status],
            );

        if (! $response->successful()
            || ($response->json('success') ?? true) === false) {
            throw new RuntimeException(
                'Meta activation failed'.$this->failure($response).'.',
            );
        }
    }

    /**
     * @return array<string,array{
     *   id:string,
     *   status:?string,
     *   effective_status:?string
     * }>
     */
    private function readStatuses(
        string $token,
        PaidGrowthMetaExecution $execution,
    ): array {
        $rows = [];

        foreach ([
            'campaign' => $execution->campaign_id,
            'adset' => $execution->adset_id,
            'ad' => $execution->ad_id,
        ] as $label => $id) {
            $response = $this->http()
                ->withToken($token)
                ->get(
                    $this->graphUrl(
                        $execution,
                        (string) $id,
                    ),
                    ['fields' => 'id,status,effective_status'],
                );

            if (! $response->successful()) {
                throw new RuntimeException(
                    'Meta '.$label.' status verification failed'
                    .$this->failure($response).'.',
                );
            }

            $rows[$label] = [
                'id' => (string) $id,
                'status' => filled($response->json('status'))
                    ? strtoupper(
                        trim((string) $response->json('status')),
                    )
                    : null,
                'effective_status' => filled(
                    $response->json('effective_status'),
                )
                    ? strtoupper(
                        trim(
                            (string) $response->json(
                                'effective_status',
                            ),
                        ),
                    )
                    : null,
            ];
        }

        return $rows;
    }

    /**
     * @return array{
     *   all_paused:bool,
     *   statuses:array<string,mixed>,
     *   errors:array<string,string>
     * }
     */
    private function rollbackToPaused(
        string $token,
        PaidGrowthMetaExecution $execution,
    ): array {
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
                $this->setStatus(
                    $token,
                    $execution,
                    (string) $id,
                    'PAUSED',
                );
            } catch (Throwable $exception) {
                report($exception);
                $errors[$label] = Str::limit(
                    $exception->getMessage(),
                    1000,
                    '',
                );
            }
        }

        $statuses = [];

        try {
            $statuses = $this->readStatuses(
                $token,
                $execution,
            );
        } catch (Throwable $exception) {
            report($exception);
            $errors['status_verification'] = Str::limit(
                $exception->getMessage(),
                1000,
                '',
            );
        }

        $allPaused = count($statuses) === 3;

        foreach ($statuses as $status) {
            if (($status['status'] ?? null) !== 'PAUSED') {
                $allPaused = false;
            }
        }

        return [
            'all_paused' => $allPaused && $errors === [],
            'statuses' => $statuses,
            'errors' => $errors,
        ];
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
