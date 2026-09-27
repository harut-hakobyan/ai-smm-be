<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\Tenant;
use Illuminate\Support\Facades\Cache;
use Throwable;

final class ManageTenantTrendRefresh
{
    public function __construct(
        private readonly RefreshTenantTrendIntelligence $refresh,
        private readonly BuildTenantTrendIntelligence $intelligence,
    ) {}

    /** @return array<string,mixed> */
    public function status(Tenant $tenant): array
    {
        $settings = $tenant->settings()->first();
        $interval = $this->intervalHours($settings?->trend_refresh_interval_hours);
        $lastRefreshed = $settings?->trend_last_refreshed_at;
        $nextRefresh = $lastRefreshed?->addHours($interval);
        $signals = $this->intelligence->build($tenant);

        return [
            'enabled' => config('social.openai.trends.enabled') === true
                && filled(config('social.openai.api_key'))
                && ($settings?->agentEnabled('trend_intelligence', true) ?? true),
            'auto_refresh' => $settings?->trend_auto_refresh !== false,
            'refresh_interval_hours' => $interval,
            'last_attempted_at' => $settings?->trend_last_attempted_at?->toIso8601String(),
            'last_refreshed_at' => $lastRefreshed?->toIso8601String(),
            'last_refresh_status' => $settings?->trend_last_refresh_status,
            'last_refresh_error' => $settings?->trend_last_refresh_error,
            'stale' => $lastRefreshed === null || $nextRefresh?->isPast() === true,
            'next_refresh_at' => $nextRefresh?->toIso8601String(),
            'active_count' => (int) ($signals['active_count'] ?? 0),
            'reliable_count' => count($signals['reliable_trends'] ?? []),
            'provisional_count' => count($signals['provisional_trends'] ?? []),
            'reliable_trends' => $signals['reliable_trends'] ?? [],
            'provisional_trends' => $signals['provisional_trends'] ?? [],
        ];
    }

    /** @return array<string,mixed> */
    public function refreshIfNeeded(
        Tenant $tenant,
        bool $force = false,
    ): array {
        $settings = $tenant->settings()->firstOrCreate(
            ['tenant_id' => $tenant->id],
        );

        if (config('social.openai.trends.enabled') !== true
            || ! filled(config('social.openai.api_key'))
            || ! $settings->agentEnabled('trend_intelligence', true)) {
            return [
                'status' => 'skipped',
                'reason' => 'Trend Intelligence is disabled or unavailable.',
                'trend_state' => $this->status($tenant),
            ];
        }

        if (! $force && $settings->trend_auto_refresh === false) {
            return [
                'status' => 'reused',
                'reason' => 'Automatic trend refresh is disabled; cached trend signals were reused.',
                'trend_state' => $this->status($tenant),
            ];
        }

        $interval = $this->intervalHours($settings->trend_refresh_interval_hours);
        $lastRefreshed = $settings->trend_last_refreshed_at;
        $stale = $lastRefreshed === null
            || $lastRefreshed->addHours($interval)->isPast();

        if (! $force && ! $stale) {
            return [
                'status' => 'reused',
                'reason' => 'Trend signals are still fresh.',
                'trend_state' => $this->status($tenant),
            ];
        }

        $lock = Cache::lock('social-trends-'.$tenant->id, 300);

        if (! $lock->get()) {
            return [
                'status' => 'in_progress',
                'reason' => 'Another trend refresh is already running; cached signals were reused.',
                'trend_state' => $this->status($tenant),
            ];
        }

        try {
            $settings->forceFill([
                'trend_last_attempted_at' => now(),
                'trend_last_refresh_status' => 'running',
                'trend_last_refresh_error' => null,
            ])->save();

            try {
                $result = $this->refresh->refresh(
                    $tenant,
                    (int) config('social.openai.trends.lookback_days', 14),
                );

                $refreshStatus = (string) ($result['status'] ?? 'refreshed');
                $successful = $refreshStatus === 'refreshed';

                $settings->forceFill([
                    'trend_last_refreshed_at' => $successful
                        ? now()
                        : $settings->trend_last_refreshed_at,
                    'trend_last_refresh_status' => $refreshStatus,
                    'trend_last_refresh_error' => null,
                ])->save();

                return [
                    'status' => $successful ? 'refreshed' : $refreshStatus,
                    'refresh' => $result,
                    'trend_state' => $this->status($tenant),
                ];
            } catch (Throwable $exception) {
                $message = mb_substr($exception->getMessage(), 0, 4000);

                $settings->forceFill([
                    'trend_last_refresh_status' => 'failed',
                    'trend_last_refresh_error' => $message,
                ])->save();

                report($exception);

                return [
                    'status' => 'failed_cached',
                    'reason' => 'Fresh trend scan failed; cached valid trend signals were reused.',
                    'error' => $message,
                    'trend_state' => $this->status($tenant),
                ];
            }
        } finally {
            $lock->release();
        }
    }

    private function intervalHours(mixed $value): int
    {
        $hours = is_numeric($value) ? (int) $value : 12;

        return in_array($hours, [3, 6, 12, 24], true)
            ? $hours
            : 12;
    }
}
