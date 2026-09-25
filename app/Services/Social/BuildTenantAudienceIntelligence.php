<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialMediaInsightSnapshot;
use App\Models\SocialMediaItem;
use App\Models\SocialPublication;
use App\Models\Tenant;
use Illuminate\Support\Collection;

final class BuildTenantAudienceIntelligence
{
    /** @return array<string,mixed> */
    public function build(Tenant $tenant, int $days = 120): array
    {
        $days = max(30, min(365, $days));

        $publications = SocialPublication::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'published')
            ->whereNotNull('instagram_media_id')
            ->where('published_at', '>=', now()->subDays($days))
            ->with('lockedDraft')
            ->latest('published_at')
            ->limit(200)
            ->get();

        $rows = collect();

        foreach ($publications as $publication) {
            $draft = $publication->lockedDraft;
            if (! $draft) continue;

            $media = SocialMediaItem::query()
                ->where('tenant_id', $tenant->id)
                ->where('platform', 'instagram')
                ->where('external_id', $publication->instagram_media_id)
                ->first();

            if (! $media) continue;

            $snapshot = SocialMediaInsightSnapshot::query()
                ->where('tenant_id', $tenant->id)
                ->where('social_media_item_id', $media->id)
                ->latest('snapshot_hour')
                ->first();

            if (! $snapshot || (int) ($snapshot->reach ?? 0) <= 0) continue;

            $base = [
                'publication_id' => $publication->id,
                'reach' => (int) ($snapshot->reach ?? 0),
                'interactions' => (int) ($snapshot->total_interactions ?? 0),
                'saved' => (int) ($snapshot->saved ?? 0),
                'shares' => (int) ($snapshot->shares ?? 0),
                'comments' => (int) ($snapshot->comments ?? 0),
            ];

            foreach ([
                'funnel_stage' => $draft->funnel_stage,
                'content_pillar' => $draft->content_pillar,
                'language' => $draft->language,
                'content_type' => $draft->content_type,
            ] as $dimension => $value) {
                if (! is_string($value) || trim($value) === '') continue;
                $rows->push([...$base, 'dimension' => $dimension, 'value' => trim($value)]);
            }
        }

        $patterns = $rows
            ->groupBy(static fn (array $row): string => $row['dimension'].'|'.$row['value'])
            ->map(fn (Collection $group): array => $this->pattern($group))
            ->sortByDesc(static fn (array $row): array => [
                $row['confidence'] === 'high' ? 2 : ($row['confidence'] === 'medium' ? 1 : 0),
                $row['signal_score'],
            ])
            ->values();

        $measuredPosts = $rows->pluck('publication_id')->unique()->count();
        $totalReach = $rows
            ->groupBy('publication_id')
            ->map(static fn (Collection $group): int => (int) ($group->first()['reach'] ?? 0))
            ->sum();

        return [
            'window_days' => $days,
            'ready' => $measuredPosts >= 8 && $totalReach >= 3000,
            'measured_posts' => $measuredPosts,
            'total_reach' => $totalReach,
            'reliable_patterns' => $patterns->whereIn('confidence', ['medium', 'high'])->take(18)->values()->all(),
            'provisional_patterns' => $patterns->where('confidence', 'low')->take(18)->values()->all(),
            'rules' => [
                'interpretation' => 'Patterns describe content performance, not personal traits of followers.',
                'low_confidence' => 'Use as exploratory evidence only.',
                'no_sensitive_inference' => true,
            ],
        ];
    }

    /** @param Collection<int,array<string,mixed>> $group */
    private function pattern(Collection $group): array
    {
        $first = $group->first();
        $sample = $group->pluck('publication_id')->unique()->count();
        $reach = (int) $group->sum('reach');
        $interactions = (int) $group->sum('interactions');
        $saved = (int) $group->sum('saved');
        $shares = (int) $group->sum('shares');
        $comments = (int) $group->sum('comments');
        $avgReach = $sample > 0 ? (int) round($reach / $sample) : 0;
        $engagement = $reach > 0 ? ($interactions / $reach) * 100 : 0.0;
        $saveRate = $reach > 0 ? ($saved / $reach) * 100 : 0.0;
        $shareRate = $reach > 0 ? ($shares / $reach) * 100 : 0.0;
        $commentRate = $reach > 0 ? ($comments / $reach) * 100 : 0.0;
        $signal = $avgReach * (1 + ($engagement + 2*$saveRate + 2*$shareRate + $commentRate) / 100);

        return [
            'dimension' => $first['dimension'],
            'value' => $first['value'],
            'sample_size' => $sample,
            'total_reach' => $reach,
            'average_reach' => $avgReach,
            'engagement_rate' => round($engagement, 3),
            'save_rate' => round($saveRate, 3),
            'share_rate' => round($shareRate, 3),
            'comment_rate' => round($commentRate, 3),
            'signal_score' => round($signal, 3),
            'confidence' => $sample >= 12 && $reach >= 5000
                ? 'high'
                : ($sample >= 5 && $reach >= 1500 ? 'medium' : 'low'),
        ];
    }
}
