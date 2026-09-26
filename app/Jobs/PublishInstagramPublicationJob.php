<?php
declare(strict_types=1);

namespace App\Jobs;

use App\Exceptions\InstagramPublicationFatalException;
use App\Exceptions\InstagramPublicationRetryableException;
use App\Models\SocialPublication;
use App\Models\SocialPublicationEvent;
use App\Services\Social\PublishInstagramCarousel;
use App\Services\Social\PublishInstagramPhoto;
use App\Services\Social\PublishInstagramReel;
use App\Services\Social\PublishInstagramStory;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Throwable;

final class PublishInstagramPublicationJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 8;
    public int $timeout = 540;

    public function __construct(
        public readonly int $tenantId,
        public readonly int $publicationId,
    ) {
    }

    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('instagram-publication-'.$this->publicationId))
                ->expireAfter(600),
        ];
    }

    public function handle(
        PublishInstagramPhoto $photoPublisher,
        PublishInstagramStory $storyPublisher,
        PublishInstagramReel $reelPublisher,
        PublishInstagramCarousel $carouselPublisher,
    ): void {
        $publication = SocialPublication::query()
            ->where('tenant_id', $this->tenantId)
            ->whereKey($this->publicationId)
            ->whereNull('archived_at')
            ->with(['lockedDraft', 'lockedVisualAsset', 'calendarItem'])
            ->first();

        if (! $publication
            || $publication->status === 'published'
            || $publication->calendarItem?->calendar_archived_at !== null
            || $publication->calendarItem?->approval_archived_at !== null
            || $publication->calendarItem?->publisher_archived_at !== null
            || $publication->lockedVisualAsset?->archived_at !== null) {
            return;
        }

        $publication->increment('attempt_count');
        $publication->refresh();

        try {
            $contentType = (string) ($publication->lockedDraft?->content_type ?? '');

            match ($contentType) {
                'photo' => $photoPublisher->publish($publication),
                'story', 'story_video' => $storyPublisher->publish($publication),
                'reel' => $reelPublisher->publish($publication),
                'carousel' => $carouselPublisher->publish($publication),
                default => throw new InstagramPublicationFatalException(
                    'Publisher does not support content type: '.$contentType,
                ),
            };
        } catch (InstagramPublicationRetryableException $exception) {
            $fresh = $publication->fresh();

            if ($fresh->attempt_count >= 7) {
                if ($fresh->status === 'reconcile_required') {
                    $fresh->forceFill([
                        'status' => 'reconcile_manual',
                        'next_attempt_at' => null,
                        'last_error' => mb_substr(
                            'Automatic reconciliation limit reached: '.$exception->getMessage(),
                            0,
                            4000,
                        ),
                    ])->save();

                    $this->event(
                        $fresh,
                        'reconcile_exhausted',
                        'Automatic reconciliation limit reached; manual reconciliation is still safe.',
                    );

                    return;
                }

                $this->failPublication(
                    $fresh,
                    'Retry limit reached: '.$exception->getMessage(),
                );

                return;
            }

            $status = $fresh->status === 'reconcile_required'
                ? 'reconcile_required'
                : 'retry_scheduled';

            $fresh->forceFill([
                'status' => $status,
                'next_attempt_at' => now()->addSeconds($exception->retryAfterSeconds),
                'last_error' => mb_substr($exception->getMessage(), 0, 4000),
            ])->save();

            $this->event(
                $fresh,
                'retry_scheduled',
                $exception->getMessage(),
                ['retry_after_seconds' => $exception->retryAfterSeconds],
            );

            $this->release($exception->retryAfterSeconds);
        } catch (InstagramPublicationFatalException $exception) {
            $this->failPublication($publication, $exception->getMessage());
        } catch (Throwable $exception) {
            report($exception);
            $this->failPublication(
                $publication,
                'Unexpected publisher failure: '.$exception->getMessage(),
            );
        }
    }

    public function failed(?Throwable $exception): void
    {
        $publication = SocialPublication::query()
            ->where('tenant_id', $this->tenantId)
            ->whereKey($this->publicationId)
            ->whereNull('archived_at')
            ->first();

        if ($publication && $publication->status !== 'published') {
            $this->failPublication(
                $publication,
                $exception?->getMessage() ?? 'Publisher job failed.',
            );
        }
    }

    private function failPublication(
        SocialPublication $publication,
        string $message,
    ): void {
        $publication->forceFill([
            'status' => 'failed',
            'last_error' => mb_substr($message, 0, 4000),
            'failed_at' => now(),
            'next_attempt_at' => null,
        ])->save();

        $this->event($publication, 'failed', $message);
    }

    /** @param array<string,mixed> $metadata */
    private function event(
        SocialPublication $publication,
        string $event,
        string $message,
        array $metadata = [],
    ): void {
        SocialPublicationEvent::query()->create([
            'tenant_id' => $publication->tenant_id,
            'social_publication_id' => $publication->id,
            'event' => $event,
            'status' => $publication->status,
            'message' => mb_substr($message, 0, 2000),
            'metadata' => $metadata,
        ]);
    }
}
