<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\MarketIntelligenceRun;
use App\Models\Tenant;
use Illuminate\Support\Facades\Cache;
use Throwable;

final class ManageTenantMarketIntelligence
{
    public function __construct(
        private readonly RefreshTenantMarketIntelligence $refresh,
    ) {}

    /** @return array<string,mixed> */
    public function status(Tenant $tenant): array
    {
        $settings = $tenant->settings()->firstOrCreate(
            ['tenant_id' => $tenant->id],
            [],
        );

        $interval = $this->intervalHours($settings->market_refresh_interval_hours);
        $lastRefreshed = $settings->market_last_refreshed_at;
        $nextRefresh = $lastRefreshed?->addHours($interval);

        $latest = MarketIntelligenceRun::query()
            ->where('tenant_id', $tenant->id)
            ->latest('id')
            ->first();

        return [
            'enabled' => config('social.openai.market.enabled') === true
                && filled(config('social.openai.api_key'))
                && $settings->agentEnabled('market_intelligence', true),
            'auto_refresh' => $settings->market_auto_refresh !== false,
            'refresh_interval_hours' => $interval,
            'market' => [
                'country' => $settings->market_country,
                'region' => $settings->market_region,
                'city' => $settings->market_city
                    ?: $tenant->businessProfile()->value('city'),
            ],
            'last_attempted_at' => $settings->market_last_attempted_at?->toIso8601String(),
            'last_refreshed_at' => $lastRefreshed?->toIso8601String(),
            'last_refresh_status' => $settings->market_last_refresh_status,
            'last_refresh_error' => $settings->market_last_refresh_error,
            'stale' => $lastRefreshed === null || $nextRefresh?->isPast() === true,
            'next_refresh_at' => $nextRefresh?->toIso8601String(),
            'latest_run' => $latest ? [
                'id' => $latest->id,
                'uuid' => $latest->uuid,
                'status' => $latest->status,
                'sources' => (int) $latest->sources_count,
                'signals' => (int) $latest->signals_count,
                'opportunities' => (int) $latest->opportunities_count,
                'confidence' => $latest->confidence,
                'completed_at' => $latest->completed_at?->toIso8601String(),
            ] : null,
        ];
    }

    /** @return array<string,mixed> */
    public function refreshIfNeeded(
        Tenant $tenant,
        bool $force = false,
        string $trigger = 'automatic',
    ): array {
        $settings = $tenant->settings()->firstOrCreate(
            ['tenant_id' => $tenant->id],
            [],
        );

        if (config('social.openai.market.enabled') !== true
            || ! filled(config('social.openai.api_key'))
            || ! $settings->agentEnabled('market_intelligence', true)) {
            return [
                'status' => 'skipped',
                'reason' => 'Market Intelligence is disabled or unavailable.',
                'market_state' => $this->status($tenant),
            ];
        }

        if (! $force && $settings->market_auto_refresh === false) {
            return [
                'status' => 'reused',
                'reason' => 'Automatic market refresh is disabled; cached market intelligence was reused.',
                'market_state' => $this->status($tenant),
            ];
        }

        $interval = $this->intervalHours($settings->market_refresh_interval_hours);
        $lastRefreshed = $settings->market_last_refreshed_at;
        $stale = $lastRefreshed === null
            || $lastRefreshed->addHours($interval)->isPast();

        if (! $force && ! $stale) {
            return [
                'status' => 'reused',
                'reason' => 'Market intelligence is still fresh.',
                'market_state' => $this->status($tenant),
            ];
        }

        $lock = Cache::lock('social-market-intelligence-'.$tenant->id, 900);

        if (! $lock->get()) {
            return [
                'status' => 'in_progress',
                'reason' => 'Another market scan is already running; cached intelligence was reused.',
                'market_state' => $this->status($tenant),
            ];
        }

        try {
            $settings->forceFill([
                'market_last_attempted_at' => now(),
                'market_last_refresh_status' => 'running',
                'market_last_refresh_error' => null,
            ])->save();

            try {
                $result = $this->refresh->refresh($tenant, $trigger);
                $refreshStatus = (string) ($result['status'] ?? 'refreshed');
                $successful = $refreshStatus === 'refreshed';

                $settings->forceFill([
                    'market_last_refreshed_at' => $successful
                        ? now()
                        : $settings->market_last_refreshed_at,
                    'market_last_refresh_status' => $refreshStatus,
                    'market_last_refresh_error' => null,
                ])->save();

                return [
                    'status' => $successful ? 'refreshed' : $refreshStatus,
                    'refresh' => $result,
                    'market_state' => $this->status($tenant),
                ];
            } catch (Throwable $exception) {
                $message = mb_substr($exception->getMessage(), 0, 4000);

                $settings->forceFill([
                    'market_last_refresh_status' => 'failed',
                    'market_last_refresh_error' => $message,
                ])->save();

                report($exception);

                return [
                    'status' => 'failed_cached',
                    'reason' => 'Fresh market scan failed; the latest completed market intelligence was kept.',
                    'error' => $message,
                    'market_state' => $this->status($tenant),
                ];
            }
        } finally {
            $lock->release();
        }
    }

    private function intervalHours(mixed $value): int
    {
        $hours = is_numeric($value) ? (int) $value : 24;

        return in_array($hours, [6, 12, 24, 48, 72, 168], true)
            ? $hours
            : 24;
    }
}
