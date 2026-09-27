<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialAssetRequest;
use App\Models\SocialSourceAsset;

final class DirectorAssetRequestMatcher
{
    public function matchesRequest(
        SocialAssetRequest $request,
        SocialSourceAsset $asset,
    ): bool {
        if ($asset->tenant_id !== $request->tenant_id
            || $asset->status !== 'active'
            || $asset->ai_enabled !== true
            || $asset->asset_type !== $request->asset_type) {
            return false;
        }

        $terms = $this->terms(
            $request->subject,
            is_array($request->match_terms) ? $request->match_terms : [],
        );

        return $this->matchesTerms($asset, $terms);
    }

    /** @param array<int,string> $matchTerms */
    public function matchesRequirement(
        SocialSourceAsset $asset,
        string $subject,
        array $matchTerms = [],
    ): bool {
        return $this->matchesTerms($asset, $this->terms($subject, $matchTerms));
    }

    /** @param array<int,string> $terms */
    private function matchesTerms(SocialSourceAsset $asset, array $terms): bool
    {
        if ($terms === []) {
            return false;
        }

        $metadata = is_array($asset->metadata) ? $asset->metadata : [];
        $profileKey = $asset->asset_type === 'video' ? 'video_profile' : 'image_profile';
        $profile = is_array($metadata[$profileKey] ?? null)
            ? $metadata[$profileKey]
            : null;

        if (! is_array($profile)) {
            return false;
        }

        $entityNames = collect(is_array($profile['business_entities'] ?? null)
            ? $profile['business_entities']
            : [])
            ->filter(static fn ($row): bool => is_array($row))
            ->filter(static fn (array $row): bool =>
                in_array($row['confidence'] ?? null, ['medium', 'high'], true)
            )
            ->pluck('name')
            ->filter(static fn ($value): bool => is_string($value))
            ->map(fn (string $value): string => $this->normalize($value))
            ->filter()
            ->values()
            ->all();

        $strongText = $this->normalize(implode(' ', array_filter([
            $asset->title,
            $asset->alt_text,
            implode(' ', is_array($asset->tags) ? $asset->tags : []),
            implode(' ', is_array($profile['tags'] ?? null) ? $profile['tags'] : []),
            implode(' ', $entityNames),
            (string) ($profile['domain_summary'] ?? ''),
            (string) ($profile['summary'] ?? ''),
        ])));

        foreach ($terms as $term) {
            $needle = $this->normalize($term);
            if ($needle === '') {
                continue;
            }

            if (str_contains(' '.$strongText.' ', ' '.$needle.' ')) {
                return true;
            }

            foreach ($entityNames as $entity) {
                if ($entity === $needle
                    || str_contains($entity, $needle)
                    || str_contains($needle, $entity)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @param array<int,string> $extra @return array<int,string> */
    private function terms(string $subject, array $extra): array
    {
        return collect([$subject, ...$extra])
            ->filter(static fn ($value): bool => is_string($value) && trim($value) !== '')
            ->map(static fn (string $value): string => trim($value))
            ->unique()
            ->take(12)
            ->values()
            ->all();
    }

    private function normalize(string $value): string
    {
        $value = mb_strtolower(trim($value));
        $value = preg_replace('/[^\pL\pN]+/u', ' ', $value) ?? $value;

        return trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
    }
}
