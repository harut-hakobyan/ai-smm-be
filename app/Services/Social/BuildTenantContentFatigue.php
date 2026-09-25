<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialContentDraft;
use App\Models\Tenant;
use Illuminate\Support\Collection;

final class BuildTenantContentFatigue
{
    /** @return array<string,mixed> */
    public function build(Tenant $tenant, int $days = 45): array
    {
        $days = max(7, min(180, $days));

        $drafts = SocialContentDraft::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('status', ['approved', 'needs_revision'])
            ->where('created_at', '>=', now()->subDays($days))
            ->latest('id')
            ->limit(120)
            ->get();

        $fingerprints = $drafts
            ->map(fn (SocialContentDraft $draft): array => $this->fingerprint($draft))
            ->values();

        return [
            'window_days' => $days,
            'sample_size' => $fingerprints->count(),
            'repeated_pillars' => $this->topValues($fingerprints, 'content_pillar'),
            'repeated_angles' => $this->topValues($fingerprints, 'angle_family'),
            'repeated_hooks' => $this->topValues($fingerprints, 'hook_family'),
            'recent_fingerprints' => $fingerprints->take(24)->all(),
            'rules' => [
                'high_similarity_threshold' => 0.72,
                'medium_similarity_threshold' => 0.52,
                'cross_language_semantics' => true,
                'director_action' => 'Diversify high-fatigue concepts; treat medium fatigue as a warning, not a ban.',
            ],
        ];
    }

    /** @param array<string,mixed> $recommendation
     *  @return array<string,mixed>
     */
    public function assessRecommendation(Tenant $tenant, array $recommendation, int $days = 45): array
    {
        $context = $this->build($tenant, $days);
        $candidate = [
            'content_pillar' => $this->normalize((string) ($recommendation['content_pillar'] ?? '')),
            'angle_family' => $this->normalize((string) ($recommendation['angle'] ?? '')),
            'hook_family' => '',
            'funnel_stage' => $this->normalize((string) ($recommendation['funnel_stage'] ?? '')),
            'content_type' => $this->normalize((string) ($recommendation['content_type'] ?? '')),
            'language' => $this->normalize((string) ($recommendation['language'] ?? '')),
            'tokens' => $this->tokens(implode(' ', [
                (string) ($recommendation['content_pillar'] ?? ''),
                (string) ($recommendation['angle'] ?? ''),
                (string) ($recommendation['target_audience'] ?? ''),
            ])),
        ];

        $matches = collect($context['recent_fingerprints'])
            ->map(fn (array $stored): array => [
                ...$stored,
                'similarity' => $this->similarity($candidate, $stored),
            ])
            ->filter(static fn (array $row): bool => $row['similarity'] >= 0.25)
            ->sortByDesc('similarity')
            ->take(5)
            ->values();

        $score = $matches->isEmpty() ? 0.0 : (float) $matches->first()['similarity'];
        $level = $score >= 0.72 ? 'high' : ($score >= 0.52 ? 'medium' : 'low');

        return [
            'level' => $level,
            'score_percent' => (int) round($score * 100),
            'matches' => $matches->all(),
        ];
    }

    /** @return array<string,mixed> */
    private function fingerprint(SocialContentDraft $draft): array
    {
        $text = implode(' ', array_filter([
            $draft->content_pillar,
            $draft->angle,
            $draft->hook,
            $draft->headline,
            $draft->caption,
        ]));

        return [
            'draft_id' => $draft->id,
            'content_pillar' => $this->normalize((string) $draft->content_pillar),
            'angle_family' => $this->normalize((string) $draft->angle),
            'hook_family' => $this->hookFamily((string) $draft->hook),
            'funnel_stage' => $this->normalize((string) $draft->funnel_stage),
            'content_type' => $this->normalize((string) $draft->content_type),
            'language' => $this->normalize((string) $draft->language),
            'semantic_summary' => mb_substr(trim((string) ($draft->angle ?: $draft->headline)), 0, 300),
            'tokens' => $this->tokens($text),
            'created_at' => $draft->created_at?->toIso8601String(),
        ];
    }

    /** @param array<string,mixed> $candidate
     *  @param array<string,mixed> $stored
     */
    private function similarity(array $candidate, array $stored): float
    {
        $score = 0.0;

        if ($candidate['content_pillar'] !== '' && $candidate['content_pillar'] === ($stored['content_pillar'] ?? '')) {
            $score += 0.28;
        }
        if ($candidate['angle_family'] !== '' && $candidate['angle_family'] === ($stored['angle_family'] ?? '')) {
            $score += 0.30;
        }
        if ($candidate['funnel_stage'] !== '' && $candidate['funnel_stage'] === ($stored['funnel_stage'] ?? '')) {
            $score += 0.08;
        }
        if ($candidate['content_type'] !== '' && $candidate['content_type'] === ($stored['content_type'] ?? '')) {
            $score += 0.05;
        }

        $score += 0.29 * $this->jaccard(
            is_array($candidate['tokens'] ?? null) ? $candidate['tokens'] : [],
            is_array($stored['tokens'] ?? null) ? $stored['tokens'] : [],
        );

        return round(min(1.0, $score), 4);
    }

    /** @param Collection<int,array<string,mixed>> $rows */
    private function topValues(Collection $rows, string $field): array
    {
        return $rows
            ->pluck($field)
            ->filter(static fn ($value): bool => is_string($value) && $value !== '')
            ->countBy()
            ->sortDesc()
            ->take(6)
            ->map(static fn (int $count, string $value): array => ['value' => $value, 'count' => $count])
            ->values()
            ->all();
    }

    private function hookFamily(string $hook): string
    {
        $normalized = $this->normalize($hook);
        if ($normalized === '') return '';
        if (str_contains($normalized, '?')) return 'question';
        if (preg_match('/(^|\s)\d+(\s|$)/u', $normalized) === 1) return 'number_list';
        if (str_starts_with($normalized, 'how ') || str_starts_with($normalized, 'как ')) return 'how_to';
        return implode(' ', array_slice($this->tokens($normalized), 0, 5));
    }

    /** @return list<string> */
    private function tokens(string $text): array
    {
        $text = $this->normalize($text);
        if ($text === '') return [];

        preg_match_all('/[\pL\pN]{3,}/u', $text, $matches);

        return collect($matches[0] ?? [])
            ->reject(static fn (string $token): bool => in_array($token, [
                'the','and','for','with','this','that','from','your','you','are',
                'это','как','для','что','или','при','մեր','այս','հետ','برای','این',
            ], true))
            ->unique()
            ->take(40)
            ->values()
            ->all();
    }

    /** @param list<string> $left @param list<string> $right */
    private function jaccard(array $left, array $right): float
    {
        if ($left === [] || $right === []) return 0.0;
        $a = array_values(array_unique($left));
        $b = array_values(array_unique($right));
        $intersection = count(array_intersect($a, $b));
        $union = count(array_unique([...$a, ...$b]));
        return $union > 0 ? $intersection / $union : 0.0;
    }

    private function normalize(string $value): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $value)));
    }
}
