<?php
declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\SocialConnection;
use App\Services\Social\RefreshInstagramConnectionCapabilities;
use Illuminate\Console\Command;
use Throwable;

final class RefreshInstagramCapabilitiesCommand extends Command
{
    protected $signature = 'social:refresh-instagram-capabilities {--tenant=}';
    protected $description = 'Re-verify effective capabilities for active Instagram connections.';

    public function handle(
        RefreshInstagramConnectionCapabilities $service,
    ): int {
        $connections = SocialConnection::query()
            ->where('platform', 'instagram')
            ->where('status', 'active')
            ->when(
                $this->option('tenant'),
                fn ($query, $tenant) =>
                    $query->where('tenant_id', (int) $tenant),
            )
            ->orderBy('id')
            ->get();

        $verified = 0;
        $failed = 0;

        foreach ($connections as $connection) {
            try {
                $result = $service->refresh($connection);
                $verified++;

                $this->line(
                    sprintf(
                        '[tenant %d] @%s: %s',
                        $connection->tenant_id,
                        $connection->username ?: 'unknown',
                        implode(', ', $result['verified_scopes']),
                    ),
                );
            } catch (Throwable $exception) {
                $failed++;
                $profileData = is_array($connection->profile_data)
                    ? $connection->profile_data
                    : [];

                $connection->forceFill([
                    'profile_data' => [
                        ...$profileData,
                        'capability_verification_error' => mb_substr(
                            $exception->getMessage(),
                            0,
                            2000,
                        ),
                        'capability_verification_failed_at' => now()->toIso8601String(),
                    ],
                ])->save();

                $this->error(
                    sprintf(
                        '[tenant %d] %s',
                        $connection->tenant_id,
                        $exception->getMessage(),
                    ),
                );

                report($exception);
            }
        }

        $this->info(
            "Instagram capabilities: {$verified} verified, {$failed} failed.",
        );

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
