<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\MetaAdsConnection;
use App\Models\PaidGrowthExecutionPackage;
use App\Models\PaidGrowthMetaExecution;
use App\Models\SocialSourceAsset;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class ExecuteApprovedPaidGrowthPackage
{
    public function __construct(
        private readonly MetaAdsWriteService $meta,
    ) {}

    public function execute(
        Tenant $tenant,
        PaidGrowthExecutionPackage $package,
        ?User $createdBy = null,
    ): PaidGrowthMetaExecution {
        if (config('social.openai.paid_growth.execution_enabled') !== true) {
            throw new RuntimeException(
                'Paid Growth Meta execution is disabled by the server safety flag.',
            );
        }

        if ((int) $package->tenant_id !== (int) $tenant->id) {
            throw new RuntimeException(
                'Paid Growth execution package does not belong to this tenant.',
            );
        }

        if ($package->status !== 'approved' || ! $package->approved_at) {
            throw new RuntimeException(
                'Approve the final execution package before creating PAUSED Meta objects.',
            );
        }

        if ($package->expires_at?->isPast()) {
            throw new RuntimeException(
                'The approved execution package expired. Build and approve a fresh package.',
            );
        }

        $this->assertLockedPackage($package);

        $connection = MetaAdsConnection::query()
            ->where('tenant_id', $tenant->id)
            ->first();

        if (! $connection
            || $connection->status !== 'active'
            || ! is_string($connection->access_token)
            || trim($connection->access_token) === '') {
            throw new RuntimeException(
                'A currently active Meta Ads connection is required.',
            );
        }

        $this->assertConnectionMatchesPackage($connection, $package);

        $draft = $package->draft()->firstOrFail();
        $sourceAssetIds = collect(
            $draft->creative_snapshot['source_asset_ids'] ?? [],
        )
            ->filter(static fn ($id): bool => is_numeric($id))
            ->map(static fn ($id): int => (int) $id)
            ->filter(static fn (int $id): bool => $id > 0)
            ->unique()
            ->values();

        if ($sourceAssetIds->count() !== 1) {
            throw new RuntimeException(
                'Paused Meta execution v1 supports exactly one verified image asset.',
            );
        }

        $asset = SocialSourceAsset::query()
            ->where('tenant_id', $tenant->id)
            ->whereKey($sourceAssetIds->first())
            ->where('status', 'active')
            ->where('ai_enabled', true)
            ->where('asset_type', 'image')
            ->first();

        if (! $asset) {
            throw new RuntimeException(
                'The approved real image asset is no longer available for this tenant.',
            );
        }

        $disk = Storage::disk($asset->disk);

        if (! $disk->exists($asset->path)) {
            throw new RuntimeException(
                'The approved real image file is missing from storage.',
            );
        }

        $idempotencyKey = hash(
            'sha256',
            implode('|', [
                'paid-growth-paused-meta-v1',
                (string) $tenant->id,
                (string) $package->uuid,
                (string) $package->version,
            ]),
        );

        $execution = PaidGrowthMetaExecution::query()
            ->where('paid_growth_execution_package_id', $package->id)
            ->first();

        if ($execution?->status === 'completed') {
            return $execution->load(['package', 'sourceAsset', 'createdBy:id,name']);
        }

        if (! $execution) {
            $execution = PaidGrowthMetaExecution::query()->create([
                'tenant_id' => $tenant->id,
                'paid_growth_execution_package_id' => $package->id,
                'created_by_user_id' => $createdBy?->id,
                'status' => 'pending',
                'idempotency_key' => $idempotencyKey,
                'graph_version' => $package->graph_version,
                'ad_account_id' => $package->ad_account_id,
                'source_asset_id' => $asset->id,
                'request_snapshot' => [
                    'package_uuid' => $package->uuid,
                    'package_version' => $package->version,
                    'campaign_payload' => $package->campaign_payload,
                    'adset_payload' => $package->adset_payload,
                    'creative_payload' => $package->creative_payload,
                    'ad_payload' => $package->ad_payload,
                    'source_asset_id' => $asset->id,
                    'all_remote_objects_must_start_paused' => true,
                    'activation_allowed' => false,
                ],
            ]);
        }

        if ($execution->status === 'running'
            && $execution->started_at
            && $execution->started_at->gt(now()->subMinutes(10))) {
            return $execution->load(['package', 'sourceAsset', 'createdBy:id,name']);
        }

        $execution->forceFill([
            'status' => 'running',
            'error' => null,
            'started_at' => now(),
            'completed_at' => null,
        ])->save();

        try {
            $token = $connection->access_token;
            $graphVersion = $package->graph_version;
            $adAccountId = $package->ad_account_id;

            if (! filled($execution->image_hash)) {
                $bytes = $disk->get($asset->path);

                if (! is_string($bytes) || $bytes === '') {
                    throw new RuntimeException(
                        'Unable to read the approved image bytes for Meta upload.',
                    );
                }

                $filename = trim((string) $asset->original_name);
                if ($filename === '') {
                    $extension = match ($asset->mime_type) {
                        'image/png' => 'png',
                        'image/webp' => 'webp',
                        default => 'jpg',
                    };
                    $filename = 'paid-growth-'.$asset->uuid.'.'.$extension;
                }

                $imageHash = $this->meta->uploadImage(
                    $token,
                    $adAccountId,
                    $bytes,
                    Str::limit($filename, 180, ''),
                    $graphVersion,
                );

                $execution->forceFill(['image_hash' => $imageHash])->save();
            }

            if (! filled($execution->campaign_id)) {
                $campaignId = $this->meta->createCampaign(
                    $token,
                    $adAccountId,
                    $package->campaign_payload,
                    $graphVersion,
                );
                $execution->forceFill(['campaign_id' => $campaignId])->save();
            }

            if (! filled($execution->adset_id)) {
                $payload = $this->replacePlaceholders(
                    $package->adset_payload,
                    [
                        '{{campaign_id}}' => $execution->campaign_id,
                        '{{image_hash}}' => $execution->image_hash,
                    ],
                );

                $adsetId = $this->meta->createAdSet(
                    $token,
                    $adAccountId,
                    $payload,
                    $graphVersion,
                );
                $execution->forceFill(['adset_id' => $adsetId])->save();
            }

            if (! filled($execution->creative_id)) {
                $payload = $this->replacePlaceholders(
                    $package->creative_payload,
                    [
                        '{{campaign_id}}' => $execution->campaign_id,
                        '{{adset_id}}' => $execution->adset_id,
                        '{{image_hash}}' => $execution->image_hash,
                    ],
                );

                $creativeId = $this->meta->createCreative(
                    $token,
                    $adAccountId,
                    $payload,
                    $graphVersion,
                );
                $execution->forceFill(['creative_id' => $creativeId])->save();
            }

            if (! filled($execution->ad_id)) {
                $payload = $this->replacePlaceholders(
                    $package->ad_payload,
                    [
                        '{{campaign_id}}' => $execution->campaign_id,
                        '{{adset_id}}' => $execution->adset_id,
                        '{{creative_id}}' => $execution->creative_id,
                        '{{image_hash}}' => $execution->image_hash,
                    ],
                );

                $adId = $this->meta->createAd(
                    $token,
                    $adAccountId,
                    $payload,
                    $graphVersion,
                );
                $execution->forceFill(['ad_id' => $adId])->save();
            }

            $statuses = $this->verifyPaused(
                $token,
                $graphVersion,
                [
                    'campaign' => (string) $execution->campaign_id,
                    'adset' => (string) $execution->adset_id,
                    'ad' => (string) $execution->ad_id,
                ],
            );

            $execution->forceFill([
                'status' => 'completed',
                'remote_statuses' => $statuses,
                'result' => [
                    'created_paused' => true,
                    'campaign_id' => $execution->campaign_id,
                    'adset_id' => $execution->adset_id,
                    'creative_id' => $execution->creative_id,
                    'ad_id' => $execution->ad_id,
                    'image_hash' => $execution->image_hash,
                    'activation_allowed' => false,
                    'real_money_execution_allowed' => false,
                ],
                'completed_at' => now(),
            ])->save();

            return $execution->refresh()->load([
                'package',
                'sourceAsset',
                'createdBy:id,name',
            ]);
        } catch (Throwable $exception) {
            $execution->forceFill([
                'status' => 'failed',
                'error' => Str::limit($exception->getMessage(), 4000, ''),
                'result' => [
                    'partial_remote_objects_preserved' => true,
                    'campaign_id' => $execution->campaign_id,
                    'adset_id' => $execution->adset_id,
                    'creative_id' => $execution->creative_id,
                    'ad_id' => $execution->ad_id,
                    'image_hash' => $execution->image_hash,
                    'activation_allowed' => false,
                ],
                'completed_at' => now(),
            ])->save();

            throw $exception;
        }
    }

    private function assertLockedPackage(
        PaidGrowthExecutionPackage $package,
    ): void {
        $campaign = $package->campaign_payload ?? [];
        $adset = $package->adset_payload ?? [];
        $ad = $package->ad_payload ?? [];
        $safety = $package->safety_constraints ?? [];

        if (($campaign['status'] ?? null) !== 'PAUSED'
            || ($adset['status'] ?? null) !== 'PAUSED'
            || ($ad['status'] ?? null) !== 'PAUSED') {
            throw new RuntimeException(
                'Refusing Meta execution because all remote objects must start PAUSED.',
            );
        }

        if (($safety['activation_allowed'] ?? true) !== false
            || ($safety['real_money_execution_allowed'] ?? true) !== false) {
            throw new RuntimeException(
                'Refusing Meta execution because the immutable package safety lock is invalid.',
            );
        }
    }

    private function assertConnectionMatchesPackage(
        MetaAdsConnection $connection,
        PaidGrowthExecutionPackage $package,
    ): void {
        $pairs = [
            'ad account' => [
                $connection->selected_ad_account_id,
                $package->ad_account_id,
            ],
            'Page' => [
                $connection->selected_page_id,
                $package->page_id,
            ],
        ];

        if (filled($package->instagram_actor_id)) {
            $pairs['Instagram actor'] = [
                $connection->selected_instagram_actor_id,
                $package->instagram_actor_id,
            ];
        }

        if (filled($package->pixel_id)) {
            $pairs['Pixel'] = [
                $connection->selected_pixel_id,
                $package->pixel_id,
            ];
        }

        foreach ($pairs as $label => [$current, $approved]) {
            if ((string) $current !== (string) $approved) {
                throw new RuntimeException(
                    'Meta '.$label
                    .' changed after execution-package approval. Build and approve a fresh package.',
                );
            }
        }

        if (strtoupper((string) $connection->selected_ad_account_currency)
            !== strtoupper((string) $package->currency)) {
            throw new RuntimeException(
                'Meta ad account currency changed after execution-package approval.',
            );
        }
    }

    /** @param array<string,string> $replace */
    private function replacePlaceholders(
        array $payload,
        array $replace,
    ): array {
        $json = json_encode(
            $payload,
            JSON_THROW_ON_ERROR
            | JSON_UNESCAPED_UNICODE
            | JSON_UNESCAPED_SLASHES,
        );

        foreach ($replace as $needle => $value) {
            $json = str_replace($needle, (string) $value, $json);
        }

        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        if (! is_array($decoded)) {
            throw new RuntimeException(
                'Unable to resolve immutable Meta payload placeholders.',
            );
        }

        return $decoded;
    }

    /**
     * @param array<string,string> $objects
     * @return array<string,array{status:?string,effective_status:?string,emergency_pause_applied:bool}>
     */
    private function verifyPaused(
        string $token,
        string $graphVersion,
        array $objects,
    ): array {
        $result = [];

        foreach ($objects as $label => $id) {
            $status = $this->meta->status($token, $id, $graphVersion);
            $emergencyPause = false;

            if (($status['status'] ?? null) !== 'PAUSED') {
                $this->meta->pauseObject($token, $id, $graphVersion);
                $emergencyPause = true;
                $status = $this->meta->status(
                    $token,
                    $id,
                    $graphVersion,
                );
            }

            if (($status['status'] ?? null) !== 'PAUSED') {
                throw new RuntimeException(
                    'Meta '.$label
                    .' did not remain PAUSED after emergency pause.',
                );
            }

            $result[$label] = [
                'status' => $status['status'],
                'effective_status' => $status['effective_status'],
                'emergency_pause_applied' => $emergencyPause,
            ];
        }

        return $result;
    }
}
