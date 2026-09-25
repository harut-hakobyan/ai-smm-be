<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Exceptions\InstagramPublicationFatalException;
use App\Exceptions\InstagramPublicationRetryableException;
use App\Models\SocialPublication;
use App\Models\SocialPublicationEvent;
use App\Models\SocialVisualAsset;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Throwable;

final class PublishInstagramCarousel
{
    public function publish(SocialPublication $publication): SocialPublication
    {
        $publication->loadMissing([
            'tenant.settings',
            'calendarItem.plan',
            'connection',
            'lockedDraft',
            'lockedVisualAsset',
        ]);

        $assets = $this->assertAllowed($publication);

        if ($publication->instagram_media_id !== null
            || $publication->status === 'published') {
            return $publication;
        }

        if ($publication->status === 'reconcile_required') {
            if ($this->reconcile($publication)) {
                return $publication->refresh();
            }

            throw new InstagramPublicationRetryableException(
                'Instagram carousel publish result is still ambiguous; reconciliation found no matching media yet.',
                120,
            );
        }

        $this->ensureChildContainers($publication, $assets);
        $publication->refresh();

        if ($publication->instagram_container_id === null) {
            $this->createParentContainer($publication);
            $publication->refresh();
        }

        $this->waitUntilContainerReady(
            $publication,
            (string) $publication->instagram_container_id,
            'carousel parent',
        );

        $this->publishContainer($publication);

        return $publication->refresh();
    }

    /**
     * @return Collection<int,SocialVisualAsset>
     */
    private function assertAllowed(
        SocialPublication $publication,
    ): Collection {
        if (config('social.publish_enabled') !== true) {
            throw new InstagramPublicationFatalException(
                'Global publishing kill switch is OFF.',
            );
        }

        if ($publication->tenant?->settings?->publishing_enabled !== true) {
            throw new InstagramPublicationFatalException(
                'Tenant publishing is disabled.',
            );
        }

        if ($publication->calendarItem?->plan?->status !== 'active') {
            throw new InstagramPublicationFatalException(
                'Publication calendar plan is no longer active.',
            );
        }

        if (! $publication->calendarItem?->isReadyToPublish()) {
            throw new InstagramPublicationFatalException(
                'Calendar item is no longer ready to publish.',
            );
        }

        if ($publication->calendarItem->locked_draft_id
                !== $publication->locked_draft_id
            || $publication->calendarItem->locked_visual_asset_id
                !== $publication->locked_visual_asset_id) {
            throw new InstagramPublicationFatalException(
                'Locked approval versions changed after publication was created.',
            );
        }

        $connection = $publication->connection;

        if (! $connection
            || $connection->platform !== 'instagram'
            || $connection->status !== 'active') {
            throw new InstagramPublicationFatalException(
                'Active Instagram connection is unavailable.',
            );
        }

        if (! in_array(
            'instagram_business_content_publish',
            $connection->scopes ?? [],
            true,
        )) {
            throw new InstagramPublicationFatalException(
                'Instagram connection does not include instagram_business_content_publish.',
            );
        }

        if ($connection->token_expires_at
            && $connection->token_expires_at->isPast()) {
            throw new InstagramPublicationFatalException(
                'Instagram access token has expired.',
            );
        }

        $draft = $publication->lockedDraft;
        $cover = $publication->lockedVisualAsset;

        if (! $draft
            || $draft->status !== 'approved'
            || $draft->content_type !== 'carousel') {
            throw new InstagramPublicationFatalException(
                'Carousel Publisher requires a Critic-approved carousel draft.',
            );
        }

        if (! $cover
            || $cover->status !== 'approved'
            || $cover->asset_type !== 'image'
            || $cover->purpose !== 'carousel_cover'
            || $cover->mime_type !== 'image/jpeg'
            || $cover->social_content_draft_id !== $draft->id
            || $cover->calendar_item_id !== $publication->calendar_item_id) {
            throw new InstagramPublicationFatalException(
                'Locked visual must be the approved carousel cover for the locked draft.',
            );
        }

        $metadata = is_array($cover->metadata)
            ? $cover->metadata
            : [];

        $setUuid = $metadata['carousel_set_uuid'] ?? null;
        $assetIds = collect($metadata['carousel_asset_ids'] ?? [])
            ->filter(static fn ($value): bool => is_numeric($value))
            ->map('intval')
            ->unique()
            ->values();

        if (! is_string($setUuid)
            || $setUuid === ''
            || $assetIds->count() !== 4
            || $assetIds->first() !== (int) $cover->id) {
            throw new InstagramPublicationFatalException(
                'Locked carousel cover does not contain a valid four-slide manifest.',
            );
        }

        $assets = SocialVisualAsset::query()
            ->where('tenant_id', $publication->tenant_id)
            ->where('calendar_item_id', $publication->calendar_item_id)
            ->where('social_content_draft_id', $draft->id)
            ->whereIn('id', $assetIds->all())
            ->get()
            ->filter(static function (
                SocialVisualAsset $asset,
            ) use ($setUuid): bool {
                $metadata = is_array($asset->metadata)
                    ? $asset->metadata
                    : [];

                return $asset->status === 'approved'
                    && $asset->asset_type === 'image'
                    && $asset->mime_type === 'image/jpeg'
                    && ($metadata['carousel_set_uuid'] ?? null) === $setUuid;
            })
            ->sortBy(static function (SocialVisualAsset $asset): int {
                $metadata = is_array($asset->metadata)
                    ? $asset->metadata
                    : [];

                return (int) ($metadata['slide_index'] ?? 0);
            })
            ->values();

        if ($assets->count() !== 4) {
            throw new InstagramPublicationFatalException(
                'Carousel manifest does not resolve to four approved JPEG slides.',
            );
        }

        $indexes = $assets
            ->map(static function (SocialVisualAsset $asset): int {
                $metadata = is_array($asset->metadata)
                    ? $asset->metadata
                    : [];

                return (int) ($metadata['slide_index'] ?? 0);
            })
            ->all();

        if ($indexes !== [1, 2, 3, 4]
            || $assets->pluck('id')->map('intval')->all()
                !== $assetIds->all()) {
            throw new InstagramPublicationFatalException(
                'Carousel slide order does not match the locked manifest.',
            );
        }

        if ($assets->first()?->purpose !== 'carousel_cover'
            || $assets->slice(1)->contains(
                static fn (SocialVisualAsset $asset): bool =>
                    $asset->purpose !== 'carousel_slide',
            )) {
            throw new InstagramPublicationFatalException(
                'Carousel slide purposes are invalid.',
            );
        }

        return $assets;
    }

    /**
     * @param Collection<int,SocialVisualAsset> $assets
     */
    private function ensureChildContainers(
        SocialPublication $publication,
        Collection $assets,
    ): void {
        $state = is_array($publication->carousel_state)
            ? $publication->carousel_state
            : [];

        $expectedAssetIds = $assets
            ->pluck('id')
            ->map('intval')
            ->values()
            ->all();

        if (($state['asset_ids'] ?? null) !== $expectedAssetIds) {
            $state = [
                'asset_ids' => $expectedAssetIds,
                'child_containers' => [],
            ];
        }

        $childrenByAsset = collect(
            is_array($state['child_containers'] ?? null)
                ? $state['child_containers']
                : [],
        )
            ->filter(static fn ($row): bool =>
                is_array($row)
                && is_numeric($row['asset_id'] ?? null)
                && is_string($row['container_id'] ?? null)
                && trim((string) $row['container_id']) !== ''
            )
            ->keyBy(static fn (array $row): int =>
                (int) $row['asset_id']
            );

        foreach ($assets as $asset) {
            $existing = $childrenByAsset->get((int) $asset->id);

            if (is_array($existing)) {
                $this->waitUntilContainerReady(
                    $publication,
                    (string) $existing['container_id'],
                    'carousel child',
                );

                continue;
            }

            $containerId = $this->createChildContainer(
                $publication,
                $asset,
            );

            $childrenByAsset->put((int) $asset->id, [
                'asset_id' => (int) $asset->id,
                'container_id' => $containerId,
            ]);

            $ordered = collect($expectedAssetIds)
                ->map(
                    static fn (int $assetId): mixed =>
                        $childrenByAsset->get($assetId),
                )
                ->filter()
                ->values()
                ->all();

            $publication->forceFill([
                'status' => 'creating_container',
                'carousel_state' => [
                    'asset_ids' => $expectedAssetIds,
                    'child_containers' => $ordered,
                ],
                'last_error' => null,
            ])->save();

            $this->event(
                $publication,
                'carousel_child_container_created',
                200,
                'Instagram carousel child container created.',
                [
                    'asset_id' => $asset->id,
                    'container_id' => $containerId,
                ],
            );

            $this->waitUntilContainerReady(
                $publication,
                $containerId,
                'carousel child',
            );
        }
    }

    private function createChildContainer(
        SocialPublication $publication,
        SocialVisualAsset $asset,
    ): string {
        $relativeAssetUrl = URL::temporarySignedRoute(
            'instagram.publish.asset',
            now()->addHours(3),
            [
                'publication' => $publication->id,
                'asset' => $asset->id,
            ],
            absolute: false,
        );

        $assetUrl = rtrim(
            (string) config('app.url'),
            '/',
        ).$relativeAssetUrl;

        try {
            $response = $this->http($publication)
                ->asForm()
                ->post(
                    $this->graphUrl(
                        $publication,
                        $publication->connection->account_id.'/media',
                    ),
                    [
                        'image_url' => $assetUrl,
                        'is_carousel_item' => 'true',
                        'access_token' => (string) $publication
                            ->connection
                            ->access_token,
                    ],
                );
        } catch (ConnectionException $exception) {
            $this->event(
                $publication,
                'carousel_child_connection_error',
                null,
                $exception->getMessage(),
                ['asset_id' => $asset->id],
            );

            throw new InstagramPublicationRetryableException(
                'Could not reach Instagram while creating a carousel child container.',
                60,
            );
        }

        if (! $response->successful()) {
            $this->throwForResponse(
                $publication,
                $response,
                'carousel_child_create_failed',
                'Instagram rejected carousel child container creation.',
            );
        }

        $containerId = $response->json('id');

        if (! is_string($containerId)
            || trim($containerId) === '') {
            throw new InstagramPublicationRetryableException(
                'Instagram carousel child response did not include an id.',
                60,
            );
        }

        return $containerId;
    }

    private function createParentContainer(
        SocialPublication $publication,
    ): void {
        $state = is_array($publication->carousel_state)
            ? $publication->carousel_state
            : [];

        $children = collect($state['child_containers'] ?? [])
            ->filter(static fn ($row): bool =>
                is_array($row)
                && is_string($row['container_id'] ?? null)
                && trim((string) $row['container_id']) !== ''
            )
            ->pluck('container_id')
            ->values();

        if ($children->count() !== 4) {
            throw new InstagramPublicationFatalException(
                'Carousel parent cannot be created until all four child containers exist.',
            );
        }

        $publication->forceFill([
            'status' => 'creating_container',
            'last_error' => null,
        ])->save();

        try {
            $response = $this->http($publication)
                ->asForm()
                ->post(
                    $this->graphUrl(
                        $publication,
                        $publication->connection->account_id.'/media',
                    ),
                    [
                        'media_type' => 'CAROUSEL',
                        'children' => $children->implode(','),
                        'caption' => $this->caption($publication),
                        'access_token' => (string) $publication
                            ->connection
                            ->access_token,
                    ],
                );
        } catch (ConnectionException $exception) {
            $this->event(
                $publication,
                'carousel_parent_connection_error',
                null,
                $exception->getMessage(),
            );

            throw new InstagramPublicationRetryableException(
                'Could not reach Instagram while creating the carousel parent container.',
                60,
            );
        }

        if (! $response->successful()) {
            $this->throwForResponse(
                $publication,
                $response,
                'carousel_parent_create_failed',
                'Instagram rejected carousel parent container creation.',
            );
        }

        $containerId = $response->json('id');

        if (! is_string($containerId)
            || trim($containerId) === '') {
            throw new InstagramPublicationRetryableException(
                'Instagram carousel parent response did not include an id.',
                60,
            );
        }

        $publication->forceFill([
            'status' => 'waiting_container',
            'instagram_container_id' => $containerId,
            'last_error' => null,
        ])->save();

        $this->event(
            $publication,
            'carousel_parent_container_created',
            $response->status(),
            'Instagram carousel parent container created.',
            [
                'container_id' => $containerId,
                'children' => $children->all(),
            ],
        );
    }

    private function waitUntilContainerReady(
        SocialPublication $publication,
        string $containerId,
        string $label,
    ): void {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            try {
                $response = $this->http($publication)->get(
                    $this->graphUrl($publication, $containerId),
                    [
                        'fields' => 'status_code,status',
                        'access_token' => (string) $publication
                            ->connection
                            ->access_token,
                    ],
                );
            } catch (ConnectionException) {
                throw new InstagramPublicationRetryableException(
                    'Could not check Instagram '.$label.' container status.',
                    45,
                );
            }

            if (! $response->successful()) {
                $this->throwForResponse(
                    $publication,
                    $response,
                    'carousel_container_status_failed',
                    'Instagram '.$label.' container status lookup failed.',
                );
            }

            $status = strtoupper(
                (string) $response->json('status_code'),
            );

            if ($status === 'FINISHED') {
                return;
            }

            if (in_array($status, ['ERROR', 'EXPIRED'], true)) {
                throw new InstagramPublicationFatalException(
                    'Instagram '.$label.' container entered '.$status.' state.',
                );
            }

            usleep(1500000);
        }

        throw new InstagramPublicationRetryableException(
            'Instagram '.$label.' container is still processing.',
            45,
        );
    }

    private function publishContainer(
        SocialPublication $publication,
    ): void {
        $publication->forceFill([
            'status' => 'publishing',
            'last_error' => null,
        ])->save();

        try {
            $response = $this->http(
                $publication,
                retry: false,
            )
                ->asForm()
                ->post(
                    $this->graphUrl(
                        $publication,
                        $publication->connection->account_id
                            .'/media_publish',
                    ),
                    [
                        'creation_id' => $publication
                            ->instagram_container_id,
                        'access_token' => (string) $publication
                            ->connection
                            ->access_token,
                    ],
                );
        } catch (ConnectionException $exception) {
            $publication->forceFill([
                'status' => 'reconcile_required',
                'last_error' => 'Network failure after carousel media_publish was sent; reconciliation required.',
                'next_attempt_at' => now()->addMinutes(2),
            ])->save();

            $this->event(
                $publication,
                'carousel_publish_ambiguous',
                null,
                $exception->getMessage(),
            );

            throw new InstagramPublicationRetryableException(
                'Instagram carousel publish response was ambiguous; reconciliation scheduled.',
                120,
            );
        }

        if (! $response->successful()) {
            if ($response->serverError()) {
                $publication->forceFill([
                    'status' => 'reconcile_required',
                    'last_error' => 'Instagram returned a server error for carousel media_publish; reconciliation required.',
                    'next_attempt_at' => now()->addMinutes(2),
                ])->save();

                $this->event(
                    $publication,
                    'carousel_publish_ambiguous',
                    $response->status(),
                    $this->responseMessage($response),
                );

                throw new InstagramPublicationRetryableException(
                    'Instagram carousel media_publish returned an ambiguous server error.',
                    120,
                );
            }

            $this->throwForResponse(
                $publication,
                $response,
                'carousel_publish_failed',
                'Instagram rejected carousel publication.',
            );
        }

        $mediaId = $response->json('id');

        if (! is_string($mediaId)
            || trim($mediaId) === '') {
            $publication->forceFill([
                'status' => 'reconcile_required',
                'last_error' => 'Instagram carousel publish response did not include a media id.',
                'next_attempt_at' => now()->addMinutes(2),
            ])->save();

            throw new InstagramPublicationRetryableException(
                'Instagram carousel publish response was incomplete; reconciliation scheduled.',
                120,
            );
        }

        $this->markPublished(
            $publication,
            $mediaId,
        );
    }

    private function reconcile(
        SocialPublication $publication,
    ): bool {
        try {
            $response = $this->http($publication)->get(
                $this->graphUrl(
                    $publication,
                    $publication->connection->account_id.'/media',
                ),
                [
                    'fields' => 'id,caption,permalink,timestamp,media_type,media_product_type',
                    'limit' => 25,
                    'access_token' => (string) $publication
                        ->connection
                        ->access_token,
                ],
            );
        } catch (ConnectionException) {
            return false;
        }

        if (! $response->successful()) {
            return false;
        }

        $expected = $this->caption($publication);
        $scheduled = $publication->scheduled_for?->subHours(2);

        foreach ($response->json('data', []) as $media) {
            if (! is_array($media)
                || ! is_string($media['id'] ?? null)
                || (string) ($media['caption'] ?? '') !== $expected) {
                continue;
            }

            $type = strtoupper(
                (string) ($media['media_type'] ?? ''),
            );
            $product = strtoupper(
                (string) ($media['media_product_type'] ?? ''),
            );

            if ($type !== 'CAROUSEL_ALBUM'
                && $product !== 'CAROUSEL') {
                continue;
            }

            $timestamp = isset($media['timestamp'])
                ? CarbonImmutable::parse(
                    (string) $media['timestamp'],
                )
                : null;

            if ($scheduled
                && $timestamp
                && $timestamp->lt($scheduled)) {
                continue;
            }

            $this->markPublished(
                $publication,
                (string) $media['id'],
                is_string($media['permalink'] ?? null)
                    ? $media['permalink']
                    : null,
                $timestamp,
            );

            $this->event(
                $publication,
                'carousel_reconciled_published_media',
                $response->status(),
                'Matched published Instagram carousel after an ambiguous publish response.',
            );

            return true;
        }

        return false;
    }

    private function markPublished(
        SocialPublication $publication,
        string $mediaId,
        ?string $permalink = null,
        mixed $publishedAt = null,
    ): void {
        if ($permalink === null) {
            try {
                $response = $this->http($publication)->get(
                    $this->graphUrl(
                        $publication,
                        $mediaId,
                    ),
                    [
                        'fields' => 'id,permalink,timestamp',
                        'access_token' => (string) $publication
                            ->connection
                            ->access_token,
                    ],
                );

                if ($response->successful()) {
                    $permalink = is_string(
                        $response->json('permalink'),
                    )
                        ? $response->json('permalink')
                        : null;
                    $publishedAt = $response->json('timestamp')
                        ?: $publishedAt;
                }
            } catch (Throwable) {
                // Publication succeeded; enrichment is best-effort only.
            }
        }

        $published = $publishedAt
            ? CarbonImmutable::parse((string) $publishedAt)
                ->setTimezone((string) config('app.timezone', 'UTC'))
            : now();

        $publication->forceFill([
            'status' => 'published',
            'instagram_media_id' => $mediaId,
            'permalink' => $permalink,
            'published_at' => $published,
            'next_attempt_at' => null,
            'last_error' => null,
            'failed_at' => null,
        ])->save();

        $publication->calendarItem()->update([
            'status' => 'published',
        ]);

        $this->event(
            $publication,
            'carousel_published',
            200,
            'Instagram carousel published successfully.',
            [
                'instagram_media_id' => $mediaId,
                'permalink' => $permalink,
                'carousel_state' => $publication->carousel_state,
            ],
        );
    }

    private function caption(
        SocialPublication $publication,
    ): string {
        $draft = $publication->lockedDraft;
        $parts = [trim((string) $draft->caption)];

        $cta = trim((string) $draft->cta);

        if ($cta !== ''
            && ! str_contains($parts[0], $cta)) {
            $parts[] = $cta;
        }

        $hashtags = collect($draft->hashtags ?? [])
            ->filter(static fn ($tag): bool =>
                is_string($tag)
                && trim($tag) !== ''
            )
            ->map(static fn (string $tag): string =>
                trim($tag)
            )
            ->unique()
            ->take(8)
            ->implode(' ');

        if ($hashtags !== '') {
            $parts[] = $hashtags;
        }

        return mb_substr(
            implode(
                "\n\n",
                array_values(array_filter($parts)),
            ),
            0,
            2200,
        );
    }

    private function graphUrl(
        SocialPublication $publication,
        string $path,
    ): string {
        $base = rtrim(
            (string) config(
                'social.instagram.graph_base_url',
                'https://graph.instagram.com',
            ),
            '/',
        );
        $version = trim(
            (string) config(
                'social.instagram.graph_version',
                '',
            ),
        );

        return $base.'/'
            .($version !== ''
                ? trim($version, '/').'/'
                : '')
            .ltrim($path, '/');
    }

    private function http(
        SocialPublication $publication,
        bool $retry = true,
    ): PendingRequest {
        $request = Http::acceptJson()
            ->connectTimeout(10)
            ->timeout(60)
            ->withHeaders([
                'User-Agent' => 'AI-SMM-Carousel-Publisher/1.0',
                'X-AI-SMM-Publication' =>
                    (string) $publication->idempotency_key,
            ]);

        return $retry
            ? $request->retry(
                2,
                750,
                throw: false,
            )
            : $request;
    }

    private function throwForResponse(
        SocialPublication $publication,
        Response $response,
        string $event,
        string $prefix,
    ): never {
        $message = $this->responseMessage($response);

        $this->event(
            $publication,
            $event,
            $response->status(),
            $message,
        );

        if ($response->status() === 429
            || $response->serverError()) {
            throw new InstagramPublicationRetryableException(
                $prefix.' '.$message,
                $response->status() === 429
                    ? 300
                    : 90,
            );
        }

        throw new InstagramPublicationFatalException(
            $prefix.' '.$message,
        );
    }

    private function responseMessage(
        Response $response,
    ): string {
        $parts = array_values(array_filter([
            $response->json('error.code'),
            $response->json('error.error_subcode'),
            $response->json('error.type'),
            is_string($response->json('error.message'))
                ? mb_substr(
                    (string) $response->json('error.message'),
                    0,
                    500,
                )
                : null,
        ], static fn ($value): bool =>
            is_string($value) || is_int($value)
        ));

        return 'HTTP '.$response->status()
            .($parts !== []
                ? ' / '.implode(
                    ' / ',
                    array_map('strval', $parts),
                )
                : '');
    }

    /**
     * @param array<string,mixed> $metadata
     */
    private function event(
        SocialPublication $publication,
        string $event,
        ?int $httpStatus,
        ?string $message,
        array $metadata = [],
    ): SocialPublicationEvent {
        return SocialPublicationEvent::query()->create([
            'tenant_id' => $publication->tenant_id,
            'social_publication_id' => $publication->id,
            'event' => $event,
            'status' => $publication->status,
            'http_status' => $httpStatus,
            'message' => $message
                ? mb_substr(
                    $message,
                    0,
                    2000,
                )
                : null,
            'metadata' => $metadata,
        ]);
    }
}
