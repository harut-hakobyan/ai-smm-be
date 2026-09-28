<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\MetaAdsConnection;
use App\Models\PaidGrowthMetaActivationEvent;
use App\Models\PaidGrowthMetaExecution;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class ActivatePaidGrowthMetaExecution
{
    public const CONFIRMATION_PHRASE = 'ACTIVATE PAID ADS';

    public function __construct(
        private readonly MetaAdsWriteService $meta,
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
        if (config('social.openai.paid_growth.activation_enabled') !== true) {
            throw new RuntimeException(
                'Paid Growth activation is disabled by the server safety flag.',
            );
        }

        if ((int) $execution->tenant_id !== (int) $tenant->id) {
            throw new RuntimeException(
                'Paid Growth Meta execution does not belong to this tenant.',
            );
        }

        if ($execution->status !== 'completed'
            || ! filled($execution->campaign_id)
            || ! filled($execution->adset_id)
            || ! filled($execution->ad_id)) {
            throw new RuntimeException(
                'Only a fully-created PAUSED Meta execution can be activated.',
            );
        }

        if (($confirmation['confirmation'] ?? '') !== self::CONFIRMATION_PHRASE) {
            throw new RuntimeException(
                'Activation confirmation phrase is invalid.',
            );
        }

        if ((string) ($confirmation['execution_uuid'] ?? '') !== (string) $execution->uuid) {
            throw new RuntimeException(
                'Activation execution confirmation does not match this Meta execution.',
            );
        }

        $package = $execution->package()->firstOrFail();

        if ($package->status !== 'approved' || ! $package->approved_at) {
            throw new RuntimeException(
                'The final execution package is no longer approved.',
            );
        }

        if ($package->expires_at?->isPast()) {
            throw new RuntimeException(
                'The approved execution package expired. Rebuild and re-approve before activation.',
            );
        }

        $confirmedBudget = is_numeric($confirmation['daily_budget'] ?? null)
            ? round((float) $confirmation['daily_budget'], 2)
            : null;
        $approvedBudget = is_numeric($package->daily_budget_major)
            ? round((float) $package->daily_budget_major, 2)
            : null;

        if ($confirmedBudget === null
            || $approvedBudget === null
            || abs($confirmedBudget - $approvedBudget) > 0.001) {
            throw new RuntimeException(
                'Activation budget confirmation does not match the approved package.',
            );
        }

        $confirmedCurrency = strtoupper(
            trim((string) ($confirmation['currency'] ?? '')),
        );
        $approvedCurrency = strtoupper(
            trim((string) $package->currency),
        );

        if ($confirmedCurrency === ''
            || $confirmedCurrency !== $approvedCurrency) {
            throw new RuntimeException(
                'Activation currency confirmation does not match the approved package.',
            );
        }

        $priorActivation = PaidGrowthMetaActivationEvent::query()
            ->where('tenant_id', $tenant->id)
            ->where('paid_growth_meta_execution_id', $execution->id)
            ->where('status', 'activated')
            ->exists();

        if ($priorActivation) {
            throw new RuntimeException(
                'This Meta execution was already activated once. Reactivation is intentionally unsupported.',
            );
        }

        $snapshot = $execution->latestSnapshot()->first();

        if (! $snapshot
            || ! $snapshot->observed_at
            || $snapshot->observed_at->lt(now()->subMinutes(30))) {
            throw new RuntimeException(
                'Activation requires a Meta monitoring snapshot from the last 30 minutes.',
            );
        }

        foreach ([
            'campaign' => $snapshot->campaign_status,
            'ad set' => $snapshot->adset_status,
            'ad' => $snapshot->ad_status,
        ] as $label => $status) {
            if ($status !== 'PAUSED') {
                throw new RuntimeException(
                    'Activation preflight requires '.$label.' status PAUSED.',
                );
            }
        }

        if ((float) $snapshot->spend > 0.0001) {
            throw new RuntimeException(
                'First activation requires zero previously reported spend for this ad.',
            );
        }

        $connection = MetaAdsConnection::query()
            ->where('tenant_id', $tenant->id)
            ->first();

        if (! $connection
            || $connection->status !== 'active'
            || ! is_string($connection->access_token)
            || trim($connection->access_token) === '') {
            throw new RuntimeException(
                'A current active Meta Ads connection is required for activation.',
            );
        }

        $this->assertConnectionMatchesPackage($connection, $package);

        $token = $connection->access_token;
        $version = $execution->graph_version;

        $livePreflight = $this->readStatuses(
            $token,
            $version,
            $execution,
        );

        foreach ($livePreflight as $label => $status) {
            if (($status['status'] ?? null) !== 'PAUSED') {
                throw new RuntimeException(
                    'Live Meta preflight requires '.$label.' configured status PAUSED.',
                );
            }
        }

        $liveInsights = $this->meta->insights(
            $token,
            (string) $execution->ad_id,
            $version,
            'maximum',
        );
        $liveSpend = is_numeric($liveInsights['spend'] ?? null)
            ? (float) $liveInsights['spend']
            : 0.0;

        if ($liveSpend > 0.0001) {
            throw new RuntimeException(
                'Live Meta preflight found previously reported spend. First activation is blocked.',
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
                'monitoring_snapshot_id' => $snapshot->id,
                'monitoring_observed_at' => $snapshot->observed_at->toIso8601String(),
                'campaign_status' => $snapshot->campaign_status,
                'adset_status' => $snapshot->adset_status,
                'ad_status' => $snapshot->ad_status,
                'reported_spend' => (float) $snapshot->spend,
                'live_reported_spend' => $liveSpend,
                'live_remote_statuses' => $livePreflight,
                'approved_daily_budget' => $approvedBudget,
                'currency' => $approvedCurrency,
                'ad_account_id' => $package->ad_account_id,
                'page_id' => $package->page_id,
                'instagram_actor_id' => $package->instagram_actor_id,
                'pixel_id' => $package->pixel_id,
            ],
        ]);

        try {
            // Keep the ad itself PAUSED until campaign and ad set are ready.
            $this->meta->activateObject(
                $token,
                (string) $execution->campaign_id,
                $version,
            );
            $this->meta->activateObject(
                $token,
                (string) $execution->adset_id,
                $version,
            );
            $this->meta->activateObject(
                $token,
                (string) $execution->ad_id,
                $version,
            );

            $statuses = $this->readStatuses(
                $token,
                $version,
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
                    'daily_budget' => $approvedBudget,
                    'currency' => $approvedCurrency,
                    'automatic_agent_activation' => false,
                    'human_confirmation_required' => true,
                ],
                'activated_at' => now(),
            ])->save();

            $result = is_array($execution->result)
                ? $execution->result
                : [];
            $result['activation'] = [
                'event_uuid' => $event->uuid,
                'activated_at' => $event->activated_at?->toIso8601String(),
                'activated_by_user_id' => $user->id,
                'daily_budget' => $approvedBudget,
                'currency' => $approvedCurrency,
            ];

            $execution->forceFill([
                'remote_statuses' => $statuses,
                'result' => $result,
            ])->save();

            return $event->refresh()->load('requestedBy:id,name');
        } catch (Throwable $exception) {
            $rollback = $this->rollbackToPaused(
                $connection->access_token,
                $version,
                $execution,
            );

            $rolledBack = ($rollback['all_paused'] ?? false) === true;

            $event->forceFill([
                'status' => $rolledBack ? 'rolled_back' : 'failed',
                'remote_statuses' => $rollback['statuses'] ?? [],
                'result' => [
                    'activated' => false,
                    'rollback_attempted' => true,
                    'rollback_all_paused' => $rolledBack,
                    'rollback_errors' => $rollback['errors'] ?? [],
                ],
                'error' => Str::limit(
                    $exception->getMessage(),
                    4000,
                    '',
                ),
                'rolled_back_at' => $rolledBack ? now() : null,
            ])->save();

            throw new RuntimeException(
                'Activation failed and PAUSE rollback was attempted: '
                .$exception->getMessage(),
            );
        }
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

        if (strtoupper((string) $connection->selected_ad_account_currency)
            !== strtoupper((string) $package->currency)) {
            throw new RuntimeException(
                'Meta ad account currency changed after package approval.',
            );
        }
    }

    /** @return array<string,array{status:?string,effective_status:?string,emergency_pause_applied:bool}> */
    private function readStatuses(
        string $token,
        string $version,
        PaidGrowthMetaExecution $execution,
    ): array {
        $result = [];

        foreach ([
            'campaign' => $execution->campaign_id,
            'adset' => $execution->adset_id,
            'ad' => $execution->ad_id,
        ] as $label => $id) {
            $status = $this->meta->status(
                $token,
                (string) $id,
                $version,
            );

            $result[$label] = [
                ...$status,
                'emergency_pause_applied' => false,
            ];
        }

        return $result;
    }

    /** @return array{all_paused:bool,statuses:array<string,mixed>,errors:array<string,string>} */
    private function rollbackToPaused(
        string $token,
        string $version,
        PaidGrowthMetaExecution $execution,
    ): array {
        $errors = [];

        foreach ([
            'ad' => $execution->ad_id,
            'adset' => $execution->adset_id,
            'campaign' => $execution->campaign_id,
        ] as $label => $id) {
            try {
                $this->meta->pauseObject(
                    $token,
                    (string) $id,
                    $version,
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

        foreach ([
            'campaign' => $execution->campaign_id,
            'adset' => $execution->adset_id,
            'ad' => $execution->ad_id,
        ] as $label => $id) {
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
                $errors[$label.'_status'] = Str::limit(
                    $exception->getMessage(),
                    1000,
                    '',
                );
            }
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
}
