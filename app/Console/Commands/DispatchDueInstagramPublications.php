<?php
declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\PublishInstagramPublicationJob;
use App\Models\SocialConnection;
use App\Models\SocialContentCalendarItem;
use App\Models\SocialPublication;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

final class DispatchDueInstagramPublications extends Command
{
    protected $signature = 'social:publish-due {--tenant=}';
    protected $description = 'Dispatch due, approved Instagram photo, Story, Reel and carousel publications when publishing switches allow it.';

    public function handle(): int
    {
        if (config('social.publish_enabled') !== true) {
            $this->line('Global publishing kill switch is OFF.');

            return self::SUCCESS;
        }

        $query = SocialContentCalendarItem::query()
            ->with([
                'tenant.settings',
                'plan',
                'lockedDraft',
                'lockedVisualAsset',
            ])
            ->whereNull('calendar_archived_at')
            ->whereNull('approval_archived_at')
            ->whereNull('publisher_archived_at')
            ->where('approval_status', 'approved')
            ->whereNotNull('ready_to_publish_at')
            ->whereNotNull('locked_draft_id')
            ->whereNotNull('locked_visual_asset_id')
            ->whereHas('lockedVisualAsset', fn ($query) =>
                $query->whereNull('archived_at')
            )
            ->where('planned_for', '<=', now())
            ->whereHas('plan', fn ($query) => $query->where('status', 'active'))
            ->orderBy('id');

        if ($tenantId = $this->option('tenant')) {
            $query->where('tenant_id', (int) $tenantId);
        }

        $dispatched = 0;

        $query->chunkById(100, function ($items) use (&$dispatched): void {
            foreach ($items as $item) {
                $settings = $item->tenant?->settings;

                if (! $settings
                    || $settings->publishing_enabled !== true
                    || ! $settings->agentEnabled('publisher')) {
                    continue;
                }

                if (! $item->isReadyToPublish()
                    || $item->lockedDraft?->status !== 'approved'
                    || $item->lockedVisualAsset?->status !== 'approved') {
                    continue;
                }

                $contentType = (string) $item->lockedDraft->content_type;
                $visual = $item->lockedVisualAsset;

                $supported = match ($contentType) {
                    'photo' => $visual->mime_type === 'image/jpeg',
                    'story' => $visual->asset_type === 'image'
                        && $visual->purpose === 'story_image'
                        && $visual->mime_type === 'image/jpeg'
                        && (int) $visual->height > (int) $visual->width,
                    'story_video' => $visual->asset_type === 'video'
                        && $visual->purpose === 'story_video'
                        && $visual->mime_type === 'video/mp4'
                        && (int) $visual->height > (int) $visual->width,
                    'reel' => $visual->asset_type === 'video'
                        && $visual->purpose === 'reel'
                        && $visual->mime_type === 'video/mp4',
                    'carousel' => $visual->asset_type === 'image'
                        && $visual->purpose === 'carousel_cover'
                        && $visual->mime_type === 'image/jpeg'
                        && collect(
                            is_array($visual->metadata)
                                ? ($visual->metadata['carousel_asset_ids'] ?? [])
                                : [],
                        )->filter(static fn ($value): bool => is_numeric($value))->unique()->count() === 4,
                    default => false,
                };

                if (! $supported) {
                    continue;
                }

                $connection = SocialConnection::query()
                    ->where('tenant_id', $item->tenant_id)
                    ->where('platform', 'instagram')
                    ->where('status', 'active')
                    ->latest('id')
                    ->first();

                if (! $connection
                    || ! in_array(
                        'instagram_business_content_publish',
                        $connection->scopes ?? [],
                        true,
                    )) {
                    continue;
                }

                $publication = SocialPublication::query()
                    ->where('calendar_item_id', $item->id)
                    ->first();

                if ($publication?->archived_at !== null
                    || $publication?->status === 'published') {
                    continue;
                }

                if (! $publication) {
                    $publication = SocialPublication::query()->create([
                        'tenant_id' => $item->tenant_id,
                        'calendar_item_id' => $item->id,
                        'social_connection_id' => $connection->id,
                        'locked_draft_id' => $item->locked_draft_id,
                        'locked_visual_asset_id' => $item->locked_visual_asset_id,
                        'idempotency_key' => (string) Str::uuid(),
                        'status' => 'pending',
                        'scheduled_for' => $item->planned_for,
                    ]);
                } elseif (
                    $publication->locked_draft_id !== $item->locked_draft_id
                    || $publication->locked_visual_asset_id !== $item->locked_visual_asset_id
                    || $publication->social_connection_id !== $connection->id
                ) {
                    $publication->forceFill([
                        'social_connection_id' => $connection->id,
                        'locked_draft_id' => $item->locked_draft_id,
                        'locked_visual_asset_id' => $item->locked_visual_asset_id,
                        'idempotency_key' => (string) Str::uuid(),
                        'status' => 'pending',
                        'scheduled_for' => $item->planned_for,
                        'attempt_count' => 0,
                        'next_attempt_at' => null,
                        'instagram_container_id' => null,
                        'carousel_state' => null,
                        'instagram_media_id' => null,
                        'permalink' => null,
                        'last_error' => null,
                        'published_at' => null,
                        'failed_at' => null,
                    ])->save();
                }

                if (! in_array(
                    $publication->status,
                    ['pending', 'retry_scheduled', 'reconcile_required'],
                    true,
                )) {
                    continue;
                }

                if ($publication->next_attempt_at
                    && $publication->next_attempt_at->isFuture()) {
                    continue;
                }

                PublishInstagramPublicationJob::dispatch(
                    (int) $publication->tenant_id,
                    (int) $publication->id,
                );

                $dispatched++;
            }
        });

        $this->info("Dispatched {$dispatched} Instagram publication job(s).");

        return self::SUCCESS;
    }
}
