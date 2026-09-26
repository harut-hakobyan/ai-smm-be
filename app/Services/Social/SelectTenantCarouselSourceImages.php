<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialContentCalendarItem;
use App\Models\SocialSourceAsset;
use App\Models\Tenant;
use RuntimeException;

final class SelectTenantCarouselSourceImages
{
    private const MIN_RELEVANCE_SCORE = 22.0;

    /**
     * Select a source reference for every carousel slide. The same real source
     * may be reused when fewer than four strong Media Library matches exist.
     *
     * @param array<string,mixed> $plan
     * @return array<int,array{
     *   asset:SocialSourceAsset,
     *   confidence:string,
     *   rationale:string,
     *   score:float,
     *   mode:string,
     *   reused:bool
     * }>
     */
    public function select(
        Tenant $tenant,
        SocialContentCalendarItem $calendarItem,
        array $plan,
        bool $allowAiImages = true,
    ): array {
        $calendarItem->loadMissing('draft');
        $draft = $calendarItem->draft;

        if (! $draft || $draft->tenant_id !== $tenant->id) {
            throw new RuntimeException(
                'Calendar item draft is unavailable for carousel source selection.',
            );
        }

        if ($draft->status !== 'approved' || $draft->content_type !== 'carousel') {
            throw new RuntimeException(
                'Carousel source selection requires a Critic-approved carousel draft.',
            );
        }

        $assets = SocialSourceAsset::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'active')
            ->where('ai_enabled', true)
            ->where('asset_type', 'image')
            ->latest('id')
            ->limit(80)
            ->get()
            ->filter(static function (SocialSourceAsset $asset): bool {
                $metadata = is_array($asset->metadata) ? $asset->metadata : [];

                return is_array($metadata['image_profile'] ?? null);
            })
            ->values();

        if ($assets->isEmpty()) {
            return [];
        }

        $slides = collect(is_array($plan['slides'] ?? null) ? $plan['slides'] : [])
            ->filter(static fn ($value): bool => is_array($value))
            ->values();

        if ($slides->isEmpty()) {
            return [];
        }

        $selected = [];
        $usedIds = [];

        foreach ($slides as $slide) {
            $slideIndex = (int) ($slide['slide_index'] ?? 0);
            if ($slideIndex < 1) {
                continue;
            }

            $ranked = $assets
                ->map(function (SocialSourceAsset $asset) use ($draft, $slide): array {
                    $metadata = is_array($asset->metadata) ? $asset->metadata : [];
                    $profile = is_array($metadata['image_profile'] ?? null)
                        ? $metadata['image_profile']
                        : [];

                    return [
                        'asset' => $asset,
                        'score' => $this->score($asset, $profile, $draft, $slide),
                    ];
                })
                ->filter(static fn (array $row): bool =>
                    (float) $row['score'] >= self::MIN_RELEVANCE_SCORE
                )
                ->sortByDesc('score')
                ->values();

            if ($ranked->isEmpty()) {
                continue;
            }

            $choice = $ranked->first(
                static fn (array $row): bool =>
                    ! in_array((int) $row['asset']->id, $usedIds, true),
            );
            $reused = false;

            if (! is_array($choice) && $allowAiImages) {
                $choice = $ranked->first();
                $reused = is_array($choice);
            }

            if (! is_array($choice)
                || ! ($choice['asset'] ?? null) instanceof SocialSourceAsset) {
                continue;
            }

            /** @var SocialSourceAsset $asset */
            $asset = $choice['asset'];
            $score = (float) $choice['score'];
            $usedIds[] = (int) $asset->id;

            $selected[$slideIndex] = [
                'asset' => $asset,
                'confidence' => $score >= 48.0 ? 'high' : 'medium',
                'score' => round($score, 3),
                'mode' => $reused ? 'ai_transform' : 'direct',
                'reused' => $reused,
                'rationale' => $this->rationale(
                    $asset,
                    $score,
                    $slideIndex,
                    $reused,
                ),
            ];
        }

        return $selected;
    }

    /**
     * @param array<string,mixed> $profile
     * @param array<string,mixed> $slide
     */
    private function score(
        SocialSourceAsset $asset,
        array $profile,
        $draft,
        array $slide,
    ): float {
        $score = match ($asset->orientation) {
            'vertical', 'square' => 8.0,
            'horizontal' => 6.0,
            default => 4.0,
        };

        $score += match ((string) ($profile['confidence'] ?? 'low')) {
            'high' => 10.0,
            'medium' => 6.0,
            default => 2.0,
        };

        $draftTokens = $this->tokens(implode(' ', array_filter([
            $draft->content_pillar,
            $draft->angle,
            $draft->hook,
            $draft->headline,
            $draft->caption,
            $draft->visual_brief,
            $slide['role'] ?? null,
            $slide['visual_direction'] ?? null,
            $slide['composition'] ?? null,
            $slide['alt_text'] ?? null,
        ])));

        $assetTokens = $this->tokens(implode(' ', array_filter([
            $asset->title,
            $asset->alt_text,
            implode(' ', is_array($asset->tags) ? $asset->tags : []),
            (string) ($profile['summary'] ?? ''),
            (string) ($profile['domain_summary'] ?? ''),
            implode(
                ' ',
                collect(is_array($profile['business_entities'] ?? null)
                    ? $profile['business_entities']
                    : [])
                    ->filter(static fn ($value): bool => is_array($value))
                    ->map(static fn (array $entity): string =>
                        trim((string) ($entity['category'] ?? '')).' '.
                        trim((string) ($entity['name'] ?? ''))
                    )
                    ->all(),
            ),
            implode(
                ' ',
                collect(is_array($profile['business_attributes'] ?? null)
                    ? $profile['business_attributes']
                    : [])
                    ->filter(static fn ($value): bool => is_array($value))
                    ->map(static fn (array $attribute): string =>
                        trim((string) ($attribute['key'] ?? '')).' '.
                        trim((string) ($attribute['value'] ?? ''))
                    )
                    ->all(),
            ),
            implode(
                ' ',
                is_array($profile['content_opportunities'] ?? null)
                    ? $profile['content_opportunities']
                    : [],
            ),
            implode(
                ' ',
                is_array($profile['tags'] ?? null)
                    ? $profile['tags']
                    : [],
            ),
        ])));

        $intersection = count(array_intersect($draftTokens, $assetTokens));
        $score += min(50.0, $intersection * 10.0);

        $score -= min(24.0, ((int) $asset->usage_count) * 4.0);

        if ($asset->last_used_at?->gt(now()->subDays(14))) {
            $score -= 12.0;
        }

        return round($score, 3);
    }

    private function rationale(
        SocialSourceAsset $asset,
        float $score,
        int $slideIndex,
        bool $reused,
    ): string {
        return sprintf(
            $reused
                ? 'Media Library image #%d reused as the real visual reference for carousel slide %d (relevance score %.1f) because no additional unique relevant image was available. AI transformation is allowed only to make this repeated source visually distinct while preserving product/subject identity.'
                : 'Media Library image #%d selected directly for carousel slide %d (relevance score %.1f). This unique relevant real image can be used without AI image generation or editing.',
            $asset->id,
            $slideIndex,
            $score,
        );
    }

    /** @return list<string> */
    private function tokens(string $text): array
    {
        $text = mb_strtolower(trim($text));
        preg_match_all('/[\pL\pN]{3,}/u', $text, $matches);

        return collect($matches[0] ?? [])
            ->unique()
            ->take(120)
            ->values()
            ->all();
    }
}
