<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialMediaVisualProfile;
use App\Models\Tenant;
use Illuminate\Support\Collection;

final class BuildTenantVisualIntelligence
{
    private const DIMENSIONS = [
        'scene_type',
        'composition',
        'human_presence',
        'lighting',
        'color_profile',
        'visual_energy',
        'authenticity',
        'text_overlay',
    ];

    /** @return array<string,mixed> */
    public function build(Tenant $tenant, int $days = 120): array
    {
        $days = max(30, min(365, $days));

        $profiles = SocialMediaVisualProfile::query()
            ->where('tenant_id', $tenant->id)
            ->where('analyzed_at', '>=', now()->subDays($days))
            ->with(['mediaItem.latestInsight'])
            ->latest('analyzed_at')
            ->limit(200)
            ->get();

        $observations = collect();

        foreach ($profiles as $profile) {
            $media = $profile->mediaItem;
            $insight = $media?->latestInsight;
            $reach = (int) ($insight?->reach ?? 0);

            if (! $media || ! $insight || $reach <= 0) {
                continue;
            }

            $base = [
                'media_id' => $media->id,
                'reach' => $reach,
                'interactions' => (int) ($insight->total_interactions ?? 0),
                'saved' => (int) ($insight->saved ?? 0),
                'shares' => (int) ($insight->shares ?? 0),
                'comments' => (int) ($insight->comments ?? 0),
            ];

            foreach (self::DIMENSIONS as $dimension) {
                $value = $profile->{$dimension};
                if (! is_string($value) || trim($value) === '') {
                    continue;
                }

                $observations->push([
                    ...$base,
                    'dimension' => $dimension,
                    'value' => trim($value),
                ]);
            }
        }

        $patterns = $observations
            ->groupBy(static fn (array $row): string => $row['dimension'].'|'.$row['value'])
            ->map(fn (Collection $group): array => $this->pattern($group))
            ->sortByDesc(static fn (array $row): array => [
                $row['confidence'] === 'high' ? 2 : ($row['confidence'] === 'medium' ? 1 : 0),
                $row['signal_score'],
            ])
            ->values();

        $measured = $observations->pluck('media_id')->unique()->count();
        $totalReach = $observations
            ->groupBy('media_id')
            ->map(static fn (Collection $group): int => (int) ($group->first()['reach'] ?? 0))
            ->sum();

        return [
            'window_days' => $days,
            'profiles' => $profiles->count(),
            'measured_media' => $measured,
            'total_reach' => $totalReach,
            'ready' => $measured >= 8 && $totalReach >= 3000,
            'reliable_patterns' => $patterns
                ->whereIn('confidence', ['medium', 'high'])
                ->take(18)
                ->values()
                ->all(),
            'provisional_patterns' => $patterns
                ->where('confidence', 'low')
                ->take(18)
                ->values()
                ->all(),
            'recent_profiles' => $profiles->take(12)->map(static fn (SocialMediaVisualProfile $profile): array => [
                'media_id' => $profile->social_media_item_id,
                'scene_type' => $profile->scene_type,
                'composition' => $profile->composition,
                'human_presence' => $profile->human_presence,
                'lighting' => $profile->lighting,
                'color_profile' => $profile->color_profile,
                'visual_energy' => $profile->visual_energy,
                'authenticity' => $profile->authenticity,
                'text_overlay' => $profile->text_overlay,
                'summary' => $profile->summary,
                'tags' => $profile->tags ?? [],
                'confidence' => $profile->confidence,
            ])->values()->all(),
            'rules' => [
                'descriptive_only' => true,
                'performance_patterns_require_measured_insights' => true,
                'low_confidence_is_exploratory' => true,
                'no_sensitive_inference' => true,
            ],
        ];
    }

    /** @param Collection<int,array<string,mixed>> $group */
    private function pattern(Collection $group): array
    {
        $first = $group->first();
        $sample = $group->pluck('media_id')->unique()->count();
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

        $signal = $avgReach * (
            1 + ($engagement + 2 * $saveRate + 2 * $shareRate + $commentRate) / 100
        );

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
