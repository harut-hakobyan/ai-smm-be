<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Exceptions\InstagramPublicationFatalException;
use App\Exceptions\InstagramPublicationRetryableException;
use App\Models\SocialPublication;
use App\Models\SocialPublicationEvent;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Throwable;

final class PublishInstagramReel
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

        $this->assertAllowed($publication);

        if ($publication->instagram_media_id !== null || $publication->status === 'published') {
            return $publication;
        }

        if ($publication->status === 'reconcile_required') {
            if ($this->reconcile($publication)) {
                return $publication->refresh();
            }

            throw new InstagramPublicationRetryableException(
                'Instagram Reel publish result is still ambiguous; reconciliation found no matching media yet.',
                120,
            );
        }

        if ($publication->instagram_container_id === null) {
            $this->createContainer($publication);
            $publication->refresh();
        }

        $this->waitUntilContainerReady($publication);
        $this->publishContainer($publication);

        return $publication->refresh();
    }

    private function assertAllowed(SocialPublication $publication): void
    {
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

        if ($publication->calendarItem->locked_draft_id !== $publication->locked_draft_id
            || $publication->calendarItem->locked_visual_asset_id !== $publication->locked_visual_asset_id) {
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

        if ($connection->token_expires_at && $connection->token_expires_at->isPast()) {
            throw new InstagramPublicationFatalException(
                'Instagram access token has expired.',
            );
        }

        $draft = $publication->lockedDraft;
        $visual = $publication->lockedVisualAsset;

        if (! $draft || $draft->status !== 'approved' || $draft->content_type !== 'reel') {
            throw new InstagramPublicationFatalException(
                'Reel Publisher requires a Critic-approved Reel draft.',
            );
        }

        if (! $visual
            || $visual->status !== 'approved'
            || $visual->asset_type !== 'video'
            || $visual->purpose !== 'reel'
            || $visual->mime_type !== 'video/mp4'
            || $visual->social_content_draft_id !== $draft->id) {
            throw new InstagramPublicationFatalException(
                'Locked visual must be an approved MP4 Reel for the locked draft.',
            );
        }
    }

    private function createContainer(SocialPublication $publication): void
    {
        $publication->forceFill([
            'status' => 'creating_container',
            'last_error' => null,
        ])->save();

        $relativeAssetUrl = URL::temporarySignedRoute(
            'instagram.publish.asset',
            now()->addHours(3),
            [
                'publication' => $publication->id,
                'asset' => $publication->locked_visual_asset_id,
            ],
            absolute: false,
        );

        $assetUrl = rtrim((string) config('app.url'), '/').$relativeAssetUrl;

        try {
            $response = $this->http($publication)->asForm()->post(
                $this->graphUrl(
                    $publication,
                    $publication->connection->account_id.'/media',
                ),
                [
                    'media_type' => 'REELS',
                    'video_url' => $assetUrl,
                    'caption' => $this->caption($publication),
                    'share_to_feed' => config('social.instagram.reels_share_to_feed', true)
                        ? 'true'
                        : 'false',
                    'access_token' => (string) $publication->connection->access_token,
                ],
            );
        } catch (ConnectionException $exception) {
            $this->event(
                $publication,
                'reel_container_connection_error',
                null,
                $exception->getMessage(),
            );

            throw new InstagramPublicationRetryableException(
                'Could not reach Instagram while creating the Reel container.',
                60,
            );
        }

        if (! $response->successful()) {
            $this->throwForResponse(
                $publication,
                $response,
                'reel_create_container_failed',
                'Instagram rejected Reel container creation.',
            );
        }

        $containerId = $response->json('id');

        if (! is_string($containerId) || $containerId === '') {
            throw new InstagramPublicationRetryableException(
                'Instagram Reel container response did not include an id.',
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
            'reel_container_created',
            $response->status(),
            'Instagram Reel container created.',
            ['container_id' => $containerId],
        );
    }

    private function waitUntilContainerReady(SocialPublication $publication): void
    {
        $containerId = (string) $publication->instagram_container_id;

        for ($attempt = 0; $attempt < 12; $attempt++) {
            try {
                $response = $this->http($publication)->get(
                    $this->graphUrl($publication, $containerId),
                    [
                        'fields' => 'status_code,status',
                        'access_token' => (string) $publication->connection->access_token,
                    ],
                );
            } catch (ConnectionException) {
                throw new InstagramPublicationRetryableException(
                    'Could not check Instagram Reel container status.',
                    60,
                );
            }

            if (! $response->successful()) {
                $this->throwForResponse(
                    $publication,
                    $response,
                    'reel_container_status_failed',
                    'Instagram Reel container status lookup failed.',
                );
            }

            $status = strtoupper((string) $response->json('status_code'));

            if ($status === 'FINISHED') {
                return;
            }

            if (in_array($status, ['ERROR', 'EXPIRED'], true)) {
                throw new InstagramPublicationFatalException(
                    'Instagram Reel container entered '.$status.' state.',
                );
            }

            usleep(2500000);
        }

        throw new InstagramPublicationRetryableException(
            'Instagram Reel container is still processing.',
            60,
        );
    }

    private function publishContainer(SocialPublication $publication): void
    {
        $publication->forceFill([
            'status' => 'publishing',
            'last_error' => null,
        ])->save();

        try {
            $response = $this->http($publication, retry: false)
                ->asForm()
                ->post(
                    $this->graphUrl(
                        $publication,
                        $publication->connection->account_id.'/media_publish',
                    ),
                    [
                        'creation_id' => $publication->instagram_container_id,
                        'access_token' => (string) $publication->connection->access_token,
                    ],
                );
        } catch (ConnectionException $exception) {
            $publication->forceFill([
                'status' => 'reconcile_required',
                'last_error' => 'Network failure after Reel media_publish was sent; reconciliation required.',
                'next_attempt_at' => now()->addMinutes(2),
            ])->save();

            $this->event(
                $publication,
                'reel_publish_ambiguous',
                null,
                $exception->getMessage(),
            );

            throw new InstagramPublicationRetryableException(
                'Instagram Reel publish response was ambiguous; reconciliation scheduled.',
                120,
            );
        }

        if (! $response->successful()) {
            if ($response->serverError()) {
                $publication->forceFill([
                    'status' => 'reconcile_required',
                    'last_error' => 'Instagram returned a server error for Reel media_publish; reconciliation required.',
                    'next_attempt_at' => now()->addMinutes(2),
                ])->save();

                $this->event(
                    $publication,
                    'reel_publish_ambiguous',
                    $response->status(),
                    $this->responseMessage($response),
                );

                throw new InstagramPublicationRetryableException(
                    'Instagram Reel media_publish returned an ambiguous server error.',
                    120,
                );
            }

            $this->throwForResponse(
                $publication,
                $response,
                'reel_publish_failed',
                'Instagram rejected Reel publication.',
            );
        }

        $mediaId = $response->json('id');

        if (! is_string($mediaId) || $mediaId === '') {
            $publication->forceFill([
                'status' => 'reconcile_required',
                'last_error' => 'Instagram Reel publish response did not include a media id.',
                'next_attempt_at' => now()->addMinutes(2),
            ])->save();

            throw new InstagramPublicationRetryableException(
                'Instagram Reel publish response was incomplete; reconciliation scheduled.',
                120,
            );
        }

        $this->markPublished($publication, $mediaId);
    }

    private function reconcile(SocialPublication $publication): bool
    {
        try {
            $response = $this->http($publication)->get(
                $this->graphUrl(
                    $publication,
                    $publication->connection->account_id.'/media',
                ),
                [
                    'fields' => 'id,caption,permalink,timestamp,media_type,media_product_type',
                    'limit' => 25,
                    'access_token' => (string) $publication->connection->access_token,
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

            $product = strtoupper((string) ($media['media_product_type'] ?? ''));
            $type = strtoupper((string) ($media['media_type'] ?? ''));

            if ($product !== 'REELS' && $type !== 'VIDEO') {
                continue;
            }

            $timestamp = isset($media['timestamp'])
                ? CarbonImmutable::parse((string) $media['timestamp'])
                : null;

            if ($scheduled && $timestamp && $timestamp->lt($scheduled)) {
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
                'reel_reconciled_published_media',
                $response->status(),
                'Matched published Instagram Reel after an ambiguous publish response.',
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
                    $this->graphUrl($publication, $mediaId),
                    [
                        'fields' => 'id,permalink,timestamp',
                        'access_token' => (string) $publication->connection->access_token,
                    ],
                );

                if ($response->successful()) {
                    $permalink = is_string($response->json('permalink'))
                        ? $response->json('permalink')
                        : null;
                    $publishedAt = $response->json('timestamp') ?: $publishedAt;
                }
            } catch (Throwable) {
                // Publishing succeeded; permalink enrichment is best-effort only.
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

        $publication->calendarItem()->update(['status' => 'published']);

        $this->event(
            $publication,
            'reel_published',
            200,
            'Instagram Reel published successfully.',
            [
                'instagram_media_id' => $mediaId,
                'permalink' => $permalink,
            ],
        );
    }

    private function caption(SocialPublication $publication): string
    {
        $draft = $publication->lockedDraft;
        $parts = [trim((string) $draft->caption)];

        $cta = trim((string) $draft->cta);

        if ($cta !== '' && ! str_contains($parts[0], $cta)) {
            $parts[] = $cta;
        }

        $hashtags = collect($draft->hashtags ?? [])
            ->filter(static fn ($tag): bool =>
                is_string($tag) && trim($tag) !== ''
            )
            ->map(static fn (string $tag): string => trim($tag))
            ->unique()
            ->take(8)
            ->implode(' ');

        if ($hashtags !== '') {
            $parts[] = $hashtags;
        }

        return mb_substr(
            implode("\n\n", array_values(array_filter($parts))),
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
        $version = trim((string) config('social.instagram.graph_version', ''));

        return $base.'/'
            .($version !== '' ? trim($version, '/').'/' : '')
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
                'User-Agent' => 'AI-SMM-Reel-Publisher/1.0',
                'X-AI-SMM-Publication' => (string) $publication->idempotency_key,
            ]);

        return $retry
            ? $request->retry(2, 750, throw: false)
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

        if ($response->status() === 429 || $response->serverError()) {
            throw new InstagramPublicationRetryableException(
                $prefix.' '.$message,
                $response->status() === 429 ? 300 : 90,
            );
        }

        throw new InstagramPublicationFatalException(
            $prefix.' '.$message,
        );
    }

    private function responseMessage(Response $response): string
    {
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
                ? ' / '.implode(' / ', array_map('strval', $parts))
                : '');
    }

    /** @param array<string,mixed> $metadata */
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
                ? mb_substr($message, 0, 2000)
                : null,
            'metadata' => $metadata,
        ]);
    }
}
