<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\MetaAdsConnection;
use App\Models\PaidGrowthExecutionPackage;
use App\Models\PaidGrowthMetaExecution;
use App\Models\SocialSourceAsset;
use App\Models\Tenant;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class ExecutePaidGrowthMetaPaused
{
    public function execute(
        Tenant $tenant,
        PaidGrowthExecutionPackage $package,
        PaidGrowthMetaExecution $execution,
    ): PaidGrowthMetaExecution {
        $this->assertFeatureEnabled();

        if ((int) $package->tenant_id !== (int) $tenant->id
            || (int) $execution->tenant_id !== (int) $tenant->id
            || (int) $execution->paid_growth_execution_package_id !== (int) $package->id) {
            throw new RuntimeException(
                'Paid Growth execution tenant/package boundary is invalid.',
            );
        }

        $this->assertPackageApproved($package);
        $this->assertPackageSnapshot($package, $execution);
        $this->assertPausedPayloads($package);

        $connection = $this->connection($tenant, $package);
        [$asset, $contents] = $this->sourceImage($tenant, $package);

        $responses = [];
        $preflight = [];
        $remote = [
            'campaign_id' => null,
            'adset_id' => null,
            'creative_id' => null,
            'ad_id' => null,
        ];

        $execution->forceFill([
            'status' => 'running',
            'started_at' => now(),
            'error' => null,
            'completed_at' => null,
        ])->save();

        try {
            $image = $this->uploadImage(
                $connection->access_token,
                $package->ad_account_id,
                $asset,
                $contents,
            );

            $execution->forceFill([
                'source_asset_id' => (string) $asset->id,
                'image_hash' => $image['hash'],
            ])->save();

            $responses['image_upload'] = $image['response'];

            $campaignPayload = $this->assertArray($package->campaign_payload);
            $preflight['campaign'] = $this->validateOnly(
                $connection->access_token,
                $package->ad_account_id.'/campaigns',
                $campaignPayload,
            );

            $campaign = $this->create(
                $connection->access_token,
                $package->ad_account_id.'/campaigns',
                $campaignPayload,
                'campaign',
            );
            $remote['campaign_id'] = $campaign['id'];
            $execution->forceFill(['campaign_id' => $campaign['id']])->save();
            $responses['campaign_create'] = $campaign['response'];

            $adsetPayload = $this->replaceTopLevel(
                $this->assertArray($package->adset_payload),
                'campaign_id',
                $campaign['id'],
            );

            $preflight['adset'] = $this->validateOnly(
                $connection->access_token,
                $package->ad_account_id.'/adsets',
                $adsetPayload,
            );

            $adset = $this->create(
                $connection->access_token,
                $package->ad_account_id.'/adsets',
                $adsetPayload,
                'ad set',
            );
            $remote['adset_id'] = $adset['id'];
            $execution->forceFill(['adset_id' => $adset['id']])->save();
            $responses['adset_create'] = $adset['response'];

            $creativePayload = $this->creativeWithImageHash(
                $this->assertArray($package->creative_payload),
                $image['hash'],
            );

            $preflight['creative'] = $this->validateOnly(
                $connection->access_token,
                $package->ad_account_id.'/adcreatives',
                $creativePayload,
            );

            $creative = $this->create(
                $connection->access_token,
                $package->ad_account_id.'/adcreatives',
                $creativePayload,
                'ad creative',
            );
            $remote['creative_id'] = $creative['id'];
            $execution->forceFill(['creative_id' => $creative['id']])->save();
            $responses['creative_create'] = $creative['response'];

            $adPayload = $this->replaceTopLevel(
                $this->replaceCreativeId(
                    $this->assertArray($package->ad_payload),
                    $creative['id'],
                ),
                'adset_id',
                $adset['id'],
            );

            $preflight['ad'] = $this->validateOnly(
                $connection->access_token,
                $package->ad_account_id.'/ads',
                $adPayload,
            );

            $ad = $this->create(
                $connection->access_token,
                $package->ad_account_id.'/ads',
                $adPayload,
                'ad',
            );
            $remote['ad_id'] = $ad['id'];
            $execution->forceFill(['ad_id' => $ad['id']])->save();
            $responses['ad_create'] = $ad['response'];

            $verification = [
                'campaign' => $this->verifyPausedObject(
                    $connection->access_token,
                    $campaign['id'],
                    'campaign',
                ),
                'adset' => $this->verifyPausedObject(
                    $connection->access_token,
                    $adset['id'],
                    'ad set',
                ),
                'ad' => $this->verifyPausedObject(
                    $connection->access_token,
                    $ad['id'],
                    'ad',
                ),
            ];

            $responses['paused_verification'] = $verification;

            $execution->forceFill([
                'status' => 'completed',
                'preflight' => $preflight,
                'responses' => $responses,
                'rollback' => null,
                'safety_snapshot' => [
                    ...($execution->safety_snapshot ?? []),
                    'all_remote_delivery_objects_verified_paused' => true,
                    'activation_allowed' => false,
                    'real_money_activation_allowed' => false,
                ],
                'completed_at' => now(),
            ])->save();

            return $execution->refresh();
        } catch (Throwable $exception) {
            $rollback = $this->rollback(
                $connection->access_token,
                $remote,
            );

            $hadRemoteObjects = collect($remote)
                ->filter(static fn ($id): bool => filled($id))
                ->isNotEmpty();
            $rollbackSucceeded = $hadRemoteObjects
                && collect($rollback)
                    ->filter(static fn (array $row): bool =>
                        ($row['attempted'] ?? false) === true
                    )
                    ->every(static fn (array $row): bool =>
                        ($row['success'] ?? false) === true
                    );

            $execution->forceFill([
                'status' => $rollbackSucceeded ? 'rolled_back' : 'failed',
                'preflight' => $preflight,
                'responses' => $responses,
                'rollback' => $rollback,
                'error' => Str::limit(
                    $exception->getMessage(),
                    4000,
                    '',
                ),
                'completed_at' => now(),
            ])->save();

            report($exception);

            return $execution->refresh();
        }
    }

    public function snapshotHash(PaidGrowthExecutionPackage $package): string
    {
        return hash(
            'sha256',
            json_encode([
                'id' => $package->id,
                'uuid' => $package->uuid,
                'version' => $package->version,
                'status' => $package->status,
                'approved_at' => $package->approved_at?->toIso8601String(),
                'graph_version' => $package->graph_version,
                'ad_account_id' => $package->ad_account_id,
                'page_id' => $package->page_id,
                'instagram_actor_id' => $package->instagram_actor_id,
                'pixel_id' => $package->pixel_id,
                'currency' => $package->currency,
                'daily_budget_major' => $package->daily_budget_major,
                'daily_budget_minor' => $package->daily_budget_minor,
                'copy_snapshot' => $package->copy_snapshot,
                'campaign_payload' => $package->campaign_payload,
                'adset_payload' => $package->adset_payload,
                'creative_payload' => $package->creative_payload,
                'ad_payload' => $package->ad_payload,
                'readiness' => $package->readiness,
                'safety_constraints' => $package->safety_constraints,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        );
    }

    private function assertFeatureEnabled(): void
    {
        if (config('social.openai.paid_growth.execution_enabled') !== true
            || config('social.openai.paid_growth.paused_write_enabled') !== true) {
            throw new RuntimeException(
                'Meta PAUSED execution is disabled by server safety switches.',
            );
        }
    }

    private function assertPackageApproved(
        PaidGrowthExecutionPackage $package,
    ): void {
        if ($package->status !== 'approved' || ! $package->approved_at) {
            throw new RuntimeException(
                'Execution package must be explicitly approved before Meta PAUSED creation.',
            );
        }

        if ($package->expires_at?->isPast()) {
            throw new RuntimeException(
                'Execution package expired. Build and approve a fresh version.',
            );
        }

        if (($package->readiness['execution_package_approved'] ?? false) !== true) {
            throw new RuntimeException(
                'Execution package approval readiness is not locked.',
            );
        }

        if (($package->readiness['activation_allowed'] ?? true) !== false
            || ($package->readiness['real_money_execution_allowed'] ?? true) !== false) {
            throw new RuntimeException(
                'Execution package activation safety lock is invalid.',
            );
        }
    }

    private function assertPackageSnapshot(
        PaidGrowthExecutionPackage $package,
        PaidGrowthMetaExecution $execution,
    ): void {
        if (! hash_equals(
            $execution->package_snapshot_hash,
            $this->snapshotHash($package),
        )) {
            throw new RuntimeException(
                'Approved execution package changed after the PAUSED write request was created.',
            );
        }
    }

    private function assertPausedPayloads(
        PaidGrowthExecutionPackage $package,
    ): void {
        foreach ([
            'campaign' => $package->campaign_payload,
            'ad set' => $package->adset_payload,
            'ad' => $package->ad_payload,
        ] as $label => $payload) {
            if (! is_array($payload) || ($payload['status'] ?? null) !== 'PAUSED') {
                throw new RuntimeException(
                    'Meta '.$label.' payload must be hard-locked to PAUSED.',
                );
            }
        }
    }

    private function connection(
        Tenant $tenant,
        PaidGrowthExecutionPackage $package,
    ): MetaAdsConnection {
        $connection = MetaAdsConnection::query()
            ->where('tenant_id', $tenant->id)
            ->first();

        if (! $connection
            || $connection->status !== 'active'
            || ! filled($connection->access_token)) {
            throw new RuntimeException(
                'Verified Meta Ads connection is required.',
            );
        }

        if ((string) $connection->selected_ad_account_id !== (string) $package->ad_account_id
            || (string) $connection->selected_page_id !== (string) $package->page_id
            || (string) ($connection->selected_instagram_actor_id ?? '')
                !== (string) ($package->instagram_actor_id ?? '')
            || (string) ($connection->selected_pixel_id ?? '')
                !== (string) ($package->pixel_id ?? '')) {
            throw new RuntimeException(
                'Verified Meta account/Page/Instagram/Pixel selections changed after package approval.',
            );
        }

        if (($connection->permissions['ads_management'] ?? null) !== 'granted') {
            throw new RuntimeException(
                'Meta ads_management permission is required for PAUSED object creation.',
            );
        }

        return $connection;
    }

    /**
     * @return array{0:SocialSourceAsset,1:string}
     */
    private function sourceImage(
        Tenant $tenant,
        PaidGrowthExecutionPackage $package,
    ): array {
        $draft = $package->draft()->firstOrFail();
        $ids = collect($draft->creative_snapshot['source_asset_ids'] ?? [])
            ->filter(static fn ($id): bool => is_numeric($id))
            ->map(static fn ($id): int => (int) $id)
            ->filter(static fn (int $id): bool => $id > 0)
            ->unique()
            ->values();

        if ($ids->count() !== 1) {
            throw new RuntimeException(
                'Meta PAUSED execution v1 supports exactly one verified image asset.',
            );
        }

        $asset = SocialSourceAsset::query()
            ->where('tenant_id', $tenant->id)
            ->whereKey($ids->first())
            ->where('status', 'active')
            ->where('ai_enabled', true)
            ->where('asset_type', 'image')
            ->first();

        if (! $asset) {
            throw new RuntimeException(
                'The approved real image asset is no longer available for this tenant.',
            );
        }

        if (! in_array(
            strtolower((string) $asset->mime_type),
            ['image/jpeg', 'image/png'],
            true,
        )) {
            throw new RuntimeException(
                'Meta PAUSED execution v1 currently supports JPEG or PNG source images only.',
            );
        }

        $disk = trim((string) $asset->disk);
        $path = trim((string) $asset->path);

        if ($disk === '' || $path === ''
            || ! Storage::disk($disk)->exists($path)) {
            throw new RuntimeException(
                'The approved source image file is missing from storage.',
            );
        }

        $contents = Storage::disk($disk)->get($path);

        if (! is_string($contents) || $contents === '') {
            throw new RuntimeException(
                'The approved source image could not be read from storage.',
            );
        }

        return [$asset, $contents];
    }

    /**
     * @return array{hash:string,response:array<string,mixed>}
     */
    private function uploadImage(
        string $token,
        string $adAccountId,
        SocialSourceAsset $asset,
        string $contents,
    ): array {
        $name = trim((string) $asset->original_name);

        if ($name === '') {
            $name = 'paid-growth-'.$asset->id
                .($asset->mime_type === 'image/png' ? '.png' : '.jpg');
        }

        $response = $this->http()
            ->withToken($token)
            ->attach('filename', $contents, $name)
            ->post($this->graphUrl($adAccountId.'/adimages'));

        if (! $response->successful()) {
            throw new RuntimeException(
                'Meta image upload failed'.$this->failure($response).'.',
            );
        }

        $images = $response->json('images', []);
        $hash = null;

        if (is_array($images)) {
            foreach ($images as $row) {
                if (is_array($row) && filled($row['hash'] ?? null)) {
                    $hash = trim((string) $row['hash']);
                    break;
                }
            }
        }

        if (! is_string($hash) || $hash === '') {
            throw new RuntimeException(
                'Meta image upload succeeded but returned no image hash.',
            );
        }

        return [
            'hash' => $hash,
            'response' => $this->safeResponse($response),
        ];
    }

    /** @return array<string,mixed> */
    private function validateOnly(
        string $token,
        string $path,
        array $payload,
    ): array {
        $response = $this->postGraph(
            $token,
            $path,
            [
                ...$payload,
                'execution_options' => ['validate_only'],
            ],
        );

        if (! $response->successful()) {
            throw new RuntimeException(
                'Meta validate-only failed for '.$path
                .$this->failure($response).'.',
            );
        }

        return $this->safeResponse($response);
    }

    /**
     * @return array{id:string,response:array<string,mixed>}
     */
    private function create(
        string $token,
        string $path,
        array $payload,
        string $label,
    ): array {
        $response = $this->postGraph($token, $path, $payload);

        if (! $response->successful()) {
            throw new RuntimeException(
                'Meta '.$label.' creation failed'
                .$this->failure($response).'.',
            );
        }

        $id = trim((string) $response->json('id'));

        if ($id === '') {
            throw new RuntimeException(
                'Meta '.$label.' creation returned no object id.',
            );
        }

        return [
            'id' => $id,
            'response' => $this->safeResponse($response),
        ];
    }

    /** @return array<string,mixed> */
    private function verifyPausedObject(
        string $token,
        string $id,
        string $label,
    ): array {
        $response = $this->http()
            ->withToken($token)
            ->get($this->graphUrl($id), [
                'fields' => 'id,status,effective_status',
            ]);

        if (! $response->successful()) {
            throw new RuntimeException(
                'Meta '.$label.' PAUSED verification failed'
                .$this->failure($response).'.',
            );
        }

        $status = strtoupper(trim((string) $response->json('status')));

        if ($status !== 'PAUSED') {
            throw new RuntimeException(
                'Meta '.$label.' was not created PAUSED; rollback was triggered.',
            );
        }

        return $this->safeResponse($response);
    }

    /** @return array<string,array<string,mixed>> */
    private function rollback(string $token, array $remote): array
    {
        $rows = [];

        foreach ([
            'ad' => $remote['ad_id'] ?? null,
            'creative' => $remote['creative_id'] ?? null,
            'adset' => $remote['adset_id'] ?? null,
            'campaign' => $remote['campaign_id'] ?? null,
        ] as $label => $id) {
            if (! filled($id)) {
                $rows[$label] = [
                    'attempted' => false,
                    'success' => false,
                ];
                continue;
            }

            try {
                $response = $this->http()
                    ->withToken($token)
                    ->delete($this->graphUrl((string) $id));

                $rows[$label] = [
                    'attempted' => true,
                    'success' => $response->successful()
                        && ($response->json('success') ?? true) !== false,
                    'http_status' => $response->status(),
                    'response' => $this->safeResponse($response),
                ];
            } catch (Throwable $exception) {
                $rows[$label] = [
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

        return $rows;
    }

    private function postGraph(
        string $token,
        string $path,
        array $payload,
    ): Response {
        return $this->http()
            ->withToken($token)
            ->asForm()
            ->post(
                $this->graphUrl($path),
                $this->graphForm($payload),
            );
    }

    /** @return array<string,string|int|float|bool|null> */
    private function graphForm(array $payload): array
    {
        $normalized = [];

        foreach ($payload as $key => $value) {
            if (is_array($value)) {
                $normalized[$key] = json_encode(
                    $value,
                    JSON_THROW_ON_ERROR
                        | JSON_UNESCAPED_SLASHES
                        | JSON_UNESCAPED_UNICODE,
                );
                continue;
            }

            $normalized[$key] = $value;
        }

        return $normalized;
    }

    /** @return array<string,mixed> */
    private function creativeWithImageHash(
        array $payload,
        string $imageHash,
    ): array {
        $story = is_array($payload['object_story_spec'] ?? null)
            ? $payload['object_story_spec']
            : [];
        $link = is_array($story['link_data'] ?? null)
            ? $story['link_data']
            : [];

        $link['image_hash'] = $imageHash;
        unset($link['picture']);

        $story['link_data'] = $link;
        $payload['object_story_spec'] = $story;

        return $payload;
    }

    /** @return array<string,mixed> */
    private function replaceCreativeId(array $payload, string $creativeId): array
    {
        $payload['creative'] = ['creative_id' => $creativeId];

        return $payload;
    }

    /** @return array<string,mixed> */
    private function replaceTopLevel(
        array $payload,
        string $key,
        string $value,
    ): array {
        $payload[$key] = $value;

        return $payload;
    }

    /** @return array<string,mixed> */
    private function assertArray(mixed $value): array
    {
        if (! is_array($value)) {
            throw new RuntimeException(
                'Approved Meta execution payload is malformed.',
            );
        }

        return $value;
    }

    private function graphUrl(string $path): string
    {
        $base = rtrim(
            (string) config(
                'social.meta_ads.graph_base_url',
                'https://graph.facebook.com',
            ),
            '/',
        );
        $version = trim(
            (string) config('social.meta_ads.graph_version', 'v24.0'),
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

        return ' (HTTP '.$response->status()
            .($parts !== []
                ? ' / '.implode(' / ', array_map('strval', $parts))
                : '')
            .')';
    }
}
