<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialContentDraft;
use App\Models\SocialVisualAsset;
use App\Models\Tenant;

final class ChooseStoryCreativeDirection
{
    /**
     * Pick one brand-compatible Story art direction while strongly avoiding
     * recent visual repetition. Revisions keep the original direction.
     *
     * @param array<string,mixed> $businessFacts
     * @param array<string,mixed> $imageProfile
     * @param array<string,mixed> $trend
     * @param array<string,mixed> $seasonality
     * @return array<string,mixed>
     */
    public function choose(
        Tenant $tenant,
        SocialContentDraft $draft,
        array $businessFacts = [],
        array $imageProfile = [],
        array $trend = [],
        array $seasonality = [],
        ?SocialVisualAsset $supersedes = null,
    ): array {
        $preserved = $this->preservedDirection($supersedes);
        if ($preserved !== null) {
            return [
                ...$preserved,
                'revision_preserved' => true,
            ];
        }

        $floral = $this->isFloral(
            $businessFacts,
            $imageProfile,
        );
        $brandSystem = $floral
            ? 'floral_brand_system'
            : 'editorial_brand_system';
        $candidates = $floral
            ? $this->floralDirections()
            : $this->editorialDirections();

        $recent = $this->recentDirections(
            $tenant,
            (int) $draft->id,
            $floral,
        );

        $scored = collect($candidates)
            ->map(function (array $candidate) use (
                $draft,
                $imageProfile,
                $trend,
                $seasonality,
                $recent,
            ): array {
                $score = 100.0;
                $score += $this->contextBonus(
                    $candidate,
                    $draft,
                    $imageProfile,
                    $trend,
                    $seasonality,
                );
                $score -= $this->repetitionPenalty(
                    $candidate,
                    $recent,
                );

                // Stable tie-breaking per draft. It creates variety without
                // random changes if the same draft is retried.
                $score += (
                    abs(crc32(
                        $draft->id.'|'.
                        $candidate['style_family'].'|'.
                        $candidate['layout_family'],
                    )) % 1000
                ) / 1000;

                return [
                    ...$candidate,
                    '_score' => round($score, 3),
                ];
            })
            ->sortByDesc('_score')
            ->values();

        /** @var array<string,mixed> $selected */
        $selected = $scored->first();

        $recentStyles = collect($recent)
            ->pluck('style_family')
            ->filter()
            ->unique()
            ->take(4)
            ->values()
            ->all();

        return [
            'brand_system' => $brandSystem,
            'style_family' => $selected['style_family'],
            'composition_family' => $selected['composition_family'],
            'palette_family' => $selected['palette_family'],
            'lighting_family' => $selected['lighting_family'],
            'layout_family' => $selected['layout_family'],
            'art_direction' => $selected['art_direction'],
            'selection_score' => $selected['_score'],
            'recently_avoided' => $recentStyles,
            'revision_preserved' => false,
            'rationale' => $recentStyles === []
                ? 'Selected a brand-compatible Story direction from the creative rotation.'
                : 'Selected a brand-compatible Story direction while penalizing recently used styles: '.
                    implode(', ', $recentStyles).'.',
        ];
    }

    /**
     * @return array<string,mixed>|null
     */
    private function preservedDirection(
        ?SocialVisualAsset $supersedes,
    ): ?array {
        if (! $supersedes || ! is_array($supersedes->metadata)) {
            return null;
        }

        $direction = $supersedes->metadata['creative_direction'] ?? null;

        if (! is_array($direction)
            || ! is_string($direction['style_family'] ?? null)
            || trim((string) $direction['style_family']) === '') {
            return null;
        }

        return $direction;
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function recentDirections(
        Tenant $tenant,
        int $draftId,
        bool $floral,
    ): array {
        return SocialVisualAsset::query()
            ->where('tenant_id', $tenant->id)
            ->where('purpose', 'story_image')
            ->where('social_content_draft_id', '!=', $draftId)
            ->latest('id')
            ->limit(30)
            ->get()
            ->unique(static fn (SocialVisualAsset $asset): string =>
                (string) ($asset->asset_group_uuid ?: 'asset-'.$asset->id)
            )
            ->take(8)
            ->map(function (SocialVisualAsset $asset) use ($floral): ?array {
                $metadata = is_array($asset->metadata)
                    ? $asset->metadata
                    : [];

                $direction = $metadata['creative_direction'] ?? null;
                if (is_array($direction)
                    && is_string($direction['style_family'] ?? null)
                    && trim((string) $direction['style_family']) !== '') {
                    return $direction;
                }

                // Existing Stories from before diversity tracking are treated
                // as the former signature style. This prevents the first new
                // Story from immediately recreating the old repeated look.
                if (($metadata['story_style_preset'] ?? null)
                    === 'premium_floral_signature'
                    || ($floral
                        && ($metadata['story_style_preset'] ?? null)
                            === 'floral_brand_system')) {
                    return [
                        'style_family' => 'romantic_pastel',
                        'composition_family' => 'centered_product',
                        'palette_family' => 'blush_cream_soft_pink',
                        'lighting_family' => 'soft_window_light',
                        'layout_family' => 'headline_top_cta_bottom',
                    ];
                }

                return null;
            })
            ->filter()
            ->values()
            ->all();
    }

    /**
     * @param array<string,mixed> $candidate
     * @param list<array<string,mixed>> $recent
     */
    private function repetitionPenalty(
        array $candidate,
        array $recent,
    ): float {
        $penalty = 0.0;
        $weights = [70.0, 48.0, 32.0, 20.0, 12.0, 8.0, 5.0, 3.0];

        foreach ($recent as $index => $direction) {
            $weight = $weights[$index] ?? 2.0;

            if (($direction['style_family'] ?? null)
                === $candidate['style_family']) {
                $penalty += $weight;
            }
            if (($direction['layout_family'] ?? null)
                === $candidate['layout_family']) {
                $penalty += $weight * 0.52;
            }
            if (($direction['composition_family'] ?? null)
                === $candidate['composition_family']) {
                $penalty += $weight * 0.44;
            }
            if (($direction['palette_family'] ?? null)
                === $candidate['palette_family']) {
                $penalty += $weight * 0.32;
            }
            if (($direction['lighting_family'] ?? null)
                === $candidate['lighting_family']) {
                $penalty += $weight * 0.24;
            }
        }

        return $penalty;
    }

    /**
     * @param array<string,mixed> $candidate
     * @param array<string,mixed> $imageProfile
     * @param array<string,mixed> $trend
     * @param array<string,mixed> $seasonality
     */
    private function contextBonus(
        array $candidate,
        SocialContentDraft $draft,
        array $imageProfile,
        array $trend,
        array $seasonality,
    ): float {
        $style = (string) $candidate['style_family'];
        $bonus = 0.0;

        $bonus += match ((string) $draft->funnel_stage) {
            'discovery' => in_array(
                $style,
                ['bright_daylight', 'macro_detail', 'modern_clean', 'vibrant_modern'],
                true,
            ) ? 12.0 : 0.0,
            'consideration' => in_array(
                $style,
                ['luxury_editorial', 'gift_moment', 'romantic_pastel'],
                true,
            ) ? 12.0 : 0.0,
            'intent' => in_array(
                $style,
                ['minimal_catalog', 'gift_moment', 'luxury_editorial'],
                true,
            ) ? 13.0 : 0.0,
            'trust' => in_array(
                $style,
                ['botanical_natural', 'artisan_workshop', 'bright_daylight'],
                true,
            ) ? 13.0 : 0.0,
            'retention' => in_array(
                $style,
                ['artisan_workshop', 'botanical_natural', 'gift_moment'],
                true,
            ) ? 12.0 : 0.0,
            default => 0.0,
        };

        $context = mb_strtolower(implode(' ', array_filter([
            $draft->content_pillar,
            $draft->angle,
            $draft->hook,
            $draft->headline,
            $draft->caption,
            $draft->visual_brief,
            json_encode(
                $trend['reliable_trends'] ?? [],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            ) ?: '',
            json_encode(
                $imageProfile,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            ) ?: '',
        ])));

        $keywordGroups = [
            'gift_moment' => [
                'gift', 'surprise', 'present', 'подар', 'сюрприз',
                'նվեր', 'անակնկալ',
            ],
            'luxury_editorial' => [
                'luxury', 'premium', 'elegant', 'wedding', 'bridal',
                'люкс', 'преми', 'свад', 'հարս', 'շքեղ',
            ],
            'macro_detail' => [
                'detail', 'macro', 'close-up', 'close up', 'texture',
                'детал', 'макро', 'մակրո', 'դետալ',
            ],
            'artisan_workshop' => [
                'behind', 'process', 'making', 'craft', 'studio',
                'процесс', 'создан', 'աշխատանք', 'պատրաստ',
            ],
            'bright_daylight' => [
                'fresh', 'new', 'morning', 'spring', 'нов', 'свеж',
                'գարուն', 'թարմ', 'նոր',
            ],
            'dark_dramatic' => [
                'dramatic', 'night', 'evening', 'mystery', 'dark',
                'вечер', 'ноч', 'темн', 'գիշեր', 'մութ',
            ],
            'modern_clean' => [
                'modern', 'clean', 'simple', 'minimal',
                'современ', 'минимал', 'մինիմալ', 'ժամանակակից',
            ],
        ];

        foreach ($keywordGroups[$style] ?? [] as $needle) {
            if (str_contains($context, $needle)) {
                $bonus += 5.5;
                break;
            }
        }

        $month = (int) (
            $seasonality['calendar']['current_month']
            ?? now()->month
        );

        if (in_array($month, [3, 4, 5], true)
            && in_array($style, ['bright_daylight', 'botanical_natural'], true)) {
            $bonus += 7.0;
        } elseif (in_array($month, [6, 7, 8], true)
            && in_array($style, ['vibrant_modern', 'bright_daylight'], true)) {
            $bonus += 7.0;
        } elseif (in_array($month, [9, 10, 11], true)
            && in_array($style, ['botanical_natural', 'dark_dramatic'], true)) {
            $bonus += 7.0;
        } elseif (in_array($month, [12, 1, 2], true)
            && in_array($style, ['luxury_editorial', 'dark_dramatic'], true)) {
            $bonus += 7.0;
        }

        return $bonus;
    }

    /**
     * @param array<string,mixed> $businessFacts
     * @param array<string,mixed> $imageProfile
     */
    private function isFloral(
        array $businessFacts,
        array $imageProfile,
    ): bool {
        $haystack = mb_strtolower(json_encode(
            [
                'business_facts' => $businessFacts,
                'image_profile' => $imageProfile,
            ],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        ) ?: '');

        foreach ([
            'flower', 'flowers', 'floral', 'florist', 'bouquet', 'rose',
            'цветок', 'цветы', 'цветоч', 'букет',
            'ծաղիկ', 'ծաղկ', 'փունջ',
        ] as $needle) {
            if (str_contains($haystack, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<array<string,string>>
     */
    private function floralDirections(): array
    {
        return [
            [
                'style_family' => 'romantic_pastel',
                'composition_family' => 'centered_product',
                'palette_family' => 'blush_cream_soft_pink',
                'lighting_family' => 'soft_window_light',
                'layout_family' => 'headline_top_cta_bottom',
                'art_direction' => 'Romantic high-end florist editorial: soft pastel atmosphere, graceful centered hero bouquet, airy negative space and quiet emotional warmth.',
            ],
            [
                'style_family' => 'luxury_editorial',
                'composition_family' => 'lower_right_product',
                'palette_family' => 'champagne_taupe_ivory',
                'lighting_family' => 'editorial_soft_shadow',
                'layout_family' => 'left_aligned_editorial',
                'art_direction' => 'Luxury magazine campaign: restrained champagne and ivory neutrals, sculpted editorial shadows, product weighted lower-right and generous left-side typography space.',
            ],
            [
                'style_family' => 'dark_dramatic',
                'composition_family' => 'right_weighted_subject',
                'palette_family' => 'berry_plum_taupe',
                'lighting_family' => 'moody_directional',
                'layout_family' => 'asymmetric_right_subject',
                'art_direction' => 'Dramatic premium floral campaign: deeper berry/plum neutrals, directional cinematic light, sophisticated contrast and asymmetric composition without losing product realism.',
            ],
            [
                'style_family' => 'bright_daylight',
                'composition_family' => 'open_spacious',
                'palette_family' => 'fresh_white_green_blush',
                'lighting_family' => 'airy_daylight',
                'layout_family' => 'centered_minimal',
                'art_direction' => 'Fresh daylight Story: bright natural environment, crisp whites and greenery, open breathing room, light optimistic mood and minimal graphic hierarchy.',
            ],
            [
                'style_family' => 'macro_detail',
                'composition_family' => 'detail_crop',
                'palette_family' => 'source_driven_macro',
                'lighting_family' => 'soft_focus_macro',
                'layout_family' => 'lower_caption_focus',
                'art_direction' => 'Editorial macro/detail Story: emphasize petals, texture, wrapping and craftsmanship with shallow depth, tactile realism and a deliberately different close visual perspective.',
            ],
            [
                'style_family' => 'gift_moment',
                'composition_family' => 'lifestyle_scene',
                'palette_family' => 'warm_romantic_neutral',
                'lighting_family' => 'lifestyle_soft',
                'layout_family' => 'story_scene_caption',
                'art_direction' => 'Gift-moment storytelling: present the bouquet as part of a tasteful real-life gifting scene using restrained props, emotional warmth and lifestyle composition.',
            ],
            [
                'style_family' => 'botanical_natural',
                'composition_family' => 'organic_tabletop',
                'palette_family' => 'sage_ivory_source',
                'lighting_family' => 'diffused_daylight',
                'layout_family' => 'left_aligned_editorial',
                'art_direction' => 'Organic botanical Story: natural textures, sage/ivory support tones, diffused daylight, understated tabletop styling and an authentic florist feel.',
            ],
            [
                'style_family' => 'artisan_workshop',
                'composition_family' => 'process_focused',
                'palette_family' => 'craft_neutral_source',
                'lighting_family' => 'studio_documentary',
                'layout_family' => 'documentary_lower_third',
                'art_direction' => 'Artisan florist workshop: polished behind-the-scenes sensibility, tactile craft details, believable studio light and documentary-style composition.',
            ],
            [
                'style_family' => 'minimal_catalog',
                'composition_family' => 'clean_product_stage',
                'palette_family' => 'ivory_source_accent',
                'lighting_family' => 'clean_studio',
                'layout_family' => 'split_editorial',
                'art_direction' => 'Minimal premium product stage: clean architectural negative space, precise product presentation, restrained source-color accent and modern catalog polish.',
            ],
            [
                'style_family' => 'vibrant_modern',
                'composition_family' => 'dynamic_full_bleed',
                'palette_family' => 'source_driven_vibrant',
                'lighting_family' => 'high_key_directional',
                'layout_family' => 'bold_asymmetric',
                'art_direction' => 'Modern energetic floral campaign: bolder source-driven color relationships, dynamic crop, contemporary asymmetry and high-energy but still premium art direction.',
            ],
        ];
    }

    /**
     * @return list<array<string,string>>
     */
    private function editorialDirections(): array
    {
        return [
            [
                'style_family' => 'luxury_editorial',
                'composition_family' => 'lower_right_product',
                'palette_family' => 'brand_neutral',
                'lighting_family' => 'editorial_soft_shadow',
                'layout_family' => 'left_aligned_editorial',
                'art_direction' => 'Luxury editorial campaign with restrained palette, soft sculpted shadows and asymmetric magazine-like composition.',
            ],
            [
                'style_family' => 'bright_daylight',
                'composition_family' => 'open_spacious',
                'palette_family' => 'light_brand_neutral',
                'lighting_family' => 'airy_daylight',
                'layout_family' => 'centered_minimal',
                'art_direction' => 'Fresh bright daylight creative with open breathing room, natural realism and minimal modern hierarchy.',
            ],
            [
                'style_family' => 'dark_dramatic',
                'composition_family' => 'right_weighted_subject',
                'palette_family' => 'deep_brand_neutral',
                'lighting_family' => 'moody_directional',
                'layout_family' => 'asymmetric_right_subject',
                'art_direction' => 'Cinematic premium creative with deeper contrast, directional light and elegant asymmetric subject placement.',
            ],
            [
                'style_family' => 'modern_clean',
                'composition_family' => 'clean_product_stage',
                'palette_family' => 'crisp_brand_neutral',
                'lighting_family' => 'clean_studio',
                'layout_family' => 'split_editorial',
                'art_direction' => 'Clean contemporary product/editorial composition with crisp structure, restrained props and precise negative space.',
            ],
            [
                'style_family' => 'macro_detail',
                'composition_family' => 'detail_crop',
                'palette_family' => 'source_driven_macro',
                'lighting_family' => 'soft_focus_macro',
                'layout_family' => 'lower_caption_focus',
                'art_direction' => 'Detail-led Story focusing on material, texture and craftsmanship with shallow depth and editorial macro framing.',
            ],
            [
                'style_family' => 'artisan_workshop',
                'composition_family' => 'process_focused',
                'palette_family' => 'craft_neutral_source',
                'lighting_family' => 'studio_documentary',
                'layout_family' => 'documentary_lower_third',
                'art_direction' => 'Polished behind-the-scenes Story with authentic process detail, documentary light and human-crafted atmosphere.',
            ],
            [
                'style_family' => 'vibrant_modern',
                'composition_family' => 'dynamic_full_bleed',
                'palette_family' => 'source_driven_vibrant',
                'lighting_family' => 'high_key_directional',
                'layout_family' => 'bold_asymmetric',
                'art_direction' => 'Bold modern social creative with dynamic crop, confident source-driven color and contemporary asymmetric movement.',
            ],
        ];
    }
}
