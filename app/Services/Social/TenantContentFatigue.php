<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialContentDraft;
use App\Models\SocialContentFingerprint;
use App\Models\Tenant;
use Illuminate\Support\Collection;

final class TenantContentFatigue
{
    /** @return array<string,mixed> */
    public function forPlanner(Tenant $tenant): array
    {
        $settings = $tenant->settings()->first();
        $enabled = $settings?->content_fatigue_enabled ?? true;
        $windowDays = max(7, min(120, (int) ($settings?->fatigue_window_days ?? 30)));
        $medium = max(25, min(90, (int) ($settings?->fatigue_medium_threshold ?? 55)));
        $high = max($medium + 1, min(100, (int) ($settings?->fatigue_high_threshold ?? 75)));

        $recent = SocialContentFingerprint::query()
            ->where('tenant_id', $tenant->id)
            ->where('created_at', '>=', now()->subDays($windowDays))
            ->latest('id')
            ->limit(80)
            ->get();

        return [
            'enabled' => $enabled,
            'window_days' => $windowDays,
            'medium_threshold_percent' => $medium,
            'high_threshold_percent' => $high,
            'repeated_themes' => $this->topValues($recent, 'theme'),
            'repeated_angles' => $this->topValues($recent, 'angle_family'),
            'repeated_hook_families' => $this->topValues($recent, 'hook_family'),
            'recent_fingerprints' => $recent
                ->take(30)
                ->map(fn (SocialContentFingerprint $fingerprint): array => $this->row($fingerprint))
                ->values()
                ->all(),
            'rules' => [
                'high_similarity_action' => 'revise_once_then_hold_if_still_high',
                'medium_similarity_action' => 'continue_with_warning',
                'cross_language_tags' => true,
                'objective' => 'Preserve creative diversity without discarding proven strategic themes.',
            ],
        ];
    }

    /** @return array<string,mixed> */
    public function assessDraft(Tenant $tenant, SocialContentDraft $draft): array
    {
        if ((int) $draft->tenant_id !== (int) $tenant->id) {
            return [
                'enabled' => true,
                'level' => 'high',
                'score' => 100,
                'matches' => [],
                'rationale' => 'Draft tenant mismatch.',
            ];
        }

        $planner = $this->forPlanner($tenant);
        $candidate = $this->fingerprint($draft);

        if ($planner['enabled'] !== true) {
            return [
                'enabled' => false,
                'level' => 'low',
                'score' => 0,
                'fingerprint' => $candidate,
                'matches' => [],
                'rationale' => 'Content fatigue protection is disabled for this tenant.',
            ];
        }

        $windowDays = (int) $planner['window_days'];

        $matches = SocialContentFingerprint::query()
            ->where('tenant_id', $tenant->id)
            ->where('social_content_draft_id', '!=', $draft->id)
            ->where('created_at', '>=', now()->subDays($windowDays))
            ->latest('id')
            ->limit(120)
            ->get()
            ->map(fn (SocialContentFingerprint $stored): array =>
                $this->compare($candidate, $stored, $windowDays)
            )
            ->filter(static fn (array $match): bool => $match['similarity'] >= 0.20)
            ->sortByDesc('similarity')
            ->take(5)
            ->values();

        $score = $matches->isEmpty()
            ? 0
            : (int) round(((float) $matches->first()['similarity']) * 100);

        $medium = (int) $planner['medium_threshold_percent'];
        $high = (int) $planner['high_threshold_percent'];
        $level = $score >= $high ? 'high' : ($score >= $medium ? 'medium' : 'low');

        return [
            'enabled' => true,
            'level' => $level,
            'score' => $score,
            'fingerprint' => $candidate,
            'matches' => $matches->all(),
            'rationale' => match ($level) {
                'high' => 'This draft is too close to recently approved content and should be diversified.',
                'medium' => 'This draft overlaps with recent content; keep the core idea but increase creative distance.',
                default => 'This draft is sufficiently distinct from recent approved content.',
            },
        ];
    }

    public function storeDraft(Tenant $tenant, SocialContentDraft $draft): SocialContentFingerprint
    {
        $fingerprint = $this->fingerprint($draft);

        return SocialContentFingerprint::query()->updateOrCreate(
            [
                'tenant_id' => $tenant->id,
                'social_content_draft_id' => $draft->id,
            ],
            $fingerprint,
        );
    }

    /** @return array<string,mixed> */
    private function fingerprint(SocialContentDraft $draft): array
    {
        $snapshot = is_array($draft->source_snapshot) ? $draft->source_snapshot : [];
        $semantic = is_array($snapshot['semantic_fingerprint'] ?? null)
            ? $snapshot['semantic_fingerprint']
            : [];

        $tags = collect(is_array($semantic['semantic_tags'] ?? null)
            ? $semantic['semantic_tags']
            : $this->fallbackTags($draft))
            ->filter(static fn ($tag): bool => is_string($tag) && trim($tag) !== '')
            ->map(fn (string $tag): string => $this->normalize($tag))
            ->filter()
            ->unique()
            ->take(12)
            ->values()
            ->all();

        $fingerprint = [
            'language' => mb_substr(trim((string) $draft->language), 0, 16) ?: null,
            'content_type' => mb_substr(trim((string) $draft->content_type), 0, 32) ?: null,
            'theme' => $this->value($semantic['theme'] ?? $draft->content_pillar),
            'angle_family' => $this->value($semantic['angle_family'] ?? $draft->angle),
            'hook_family' => $this->value(
                $semantic['hook_family'] ?? $this->hookFamily((string) $draft->hook),
                64,
            ),
            'benefit_family' => $this->value(
                $semantic['benefit_family'] ?? $draft->funnel_stage,
            ),
            'cta_family' => $this->value(
                $semantic['cta_family'] ?? $this->ctaFamily((string) $draft->cta),
                64,
            ),
            'semantic_summary' => $this->text(
                $semantic['semantic_summary']
                    ?? trim((string) $draft->headline.' '.(string) $draft->angle),
                600,
            ),
            'tags' => $tags,
        ];

        $fingerprint['fingerprint_hash'] = hash(
            'sha256',
            json_encode([
                $fingerprint['theme'],
                $fingerprint['angle_family'],
                $fingerprint['hook_family'],
                $fingerprint['benefit_family'],
                $fingerprint['cta_family'],
                $fingerprint['tags'],
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        );

        return $fingerprint;
    }

    /** @param array<string,mixed> $candidate */
    private function compare(array $candidate, SocialContentFingerprint $stored, int $windowDays): array
    {
        $score = 0.0;
        $overlap = [];

        foreach ([
            'theme' => 0.20,
            'angle_family' => 0.27,
            'hook_family' => 0.14,
            'benefit_family' => 0.14,
            'cta_family' => 0.05,
        ] as $field => $weight) {
            $left = $this->normalize((string) ($candidate[$field] ?? ''));
            $right = $this->normalize((string) ($stored->{$field} ?? ''));

            if ($left !== '' && $right !== '') {
                if ($left === $right) {
                    $score += $weight;
                    $overlap[] = $field;
                } elseif ($this->tokenSimilarity($left, $right) >= 0.66) {
                    $score += $weight * 0.65;
                    $overlap[] = $field.'_partial';
                }
            }
        }

        $tagSimilarity = $this->jaccard(
            is_array($candidate['tags'] ?? null) ? $candidate['tags'] : [],
            is_array($stored->tags) ? $stored->tags : [],
        );

        if ($tagSimilarity > 0) {
            $score += 0.20 * $tagSimilarity;
            $overlap[] = 'semantic_tags';
        }

        $ageDays = max(0, (int) ($stored->created_at?->diffInDays(now()) ?? 0));
        $decay = max(0.60, 1 - (($ageDays / max(1, $windowDays)) * 0.40));
        $similarity = min(1.0, $score * $decay);

        return [
            'draft_id' => $stored->social_content_draft_id,
            'similarity' => round($similarity, 4),
            'overlap' => $overlap,
            'theme' => $stored->theme,
            'angle_family' => $stored->angle_family,
            'hook_family' => $stored->hook_family,
            'benefit_family' => $stored->benefit_family,
            'cta_family' => $stored->cta_family,
            'semantic_summary' => $stored->semantic_summary,
            'tags' => $stored->tags ?? [],
            'created_at' => $stored->created_at?->toIso8601String(),
        ];
    }

    /** @return list<string> */
    private function fallbackTags(SocialContentDraft $draft): array
    {
        $text = implode(' ', array_filter([
            $draft->content_pillar,
            $draft->angle,
            $draft->headline,
            $draft->hook,
            implode(' ', $draft->hashtags ?? []),
        ]));

        preg_match_all('/[\pL\pN]{4,}/u', mb_strtolower($text), $matches);

        return array_slice(array_values(array_unique($matches[0] ?? [])), 0, 12);
    }

    /** @return list<array{value:string,count:int}> */
    private function topValues(Collection $items, string $field): array
    {
        return $items
            ->map(fn (SocialContentFingerprint $item): string => trim((string) $item->{$field}))
            ->filter()
            ->countBy()
            ->sortDesc()
            ->take(6)
            ->map(static fn (int $count, string $value): array => [
                'value' => $value,
                'count' => $count,
            ])
            ->values()
            ->all();
    }

    /** @return array<string,mixed> */
    private function row(SocialContentFingerprint $fingerprint): array
    {
        return [
            'draft_id' => $fingerprint->social_content_draft_id,
            'language' => $fingerprint->language,
            'content_type' => $fingerprint->content_type,
            'theme' => $fingerprint->theme,
            'angle_family' => $fingerprint->angle_family,
            'hook_family' => $fingerprint->hook_family,
            'benefit_family' => $fingerprint->benefit_family,
            'cta_family' => $fingerprint->cta_family,
            'semantic_summary' => $fingerprint->semantic_summary,
            'tags' => $fingerprint->tags ?? [],
        ];
    }

    /** @param list<string> $left @param list<string> $right */
    private function jaccard(array $left, array $right): float
    {
        $a = array_values(array_unique(array_filter(array_map(
            fn ($value): string => $this->normalize((string) $value),
            $left,
        ))));
        $b = array_values(array_unique(array_filter(array_map(
            fn ($value): string => $this->normalize((string) $value),
            $right,
        ))));

        if ($a === [] || $b === []) {
            return 0.0;
        }

        $intersection = count(array_intersect($a, $b));
        $union = count(array_unique([...$a, ...$b]));

        return $union > 0 ? $intersection / $union : 0.0;
    }

    private function tokenSimilarity(string $left, string $right): float
    {
        return $this->jaccard(
            preg_split('/\s+/u', $left) ?: [],
            preg_split('/\s+/u', $right) ?: [],
        );
    }

    private function hookFamily(string $hook): string
    {
        $value = mb_strtolower(trim($hook));

        if ($value === '') return 'other';
        if (str_contains($value, '?')) return 'question';
        if (preg_match('/(^|\s)\d+[\s\.:\-]/u', $value) === 1) return 'list';
        if (preg_match('/\bhow\b|\bкак\b|ինչպես/u', $value) === 1) return 'how_to';
        if (preg_match('/\bwhy\b|\bпочему\b|ինչու/u', $value) === 1) return 'explanation';

        return 'statement';
    }

    private function ctaFamily(string $cta): string
    {
        $value = mb_strtolower(trim($cta));

        if ($value === '') return 'none';
        if (preg_match('/book|reserve|брон|ամրագր/u', $value) === 1) return 'book';
        if (preg_match('/dm|message|contact|напиш|связ|գրեք|կապ/u', $value) === 1) return 'contact';
        if (preg_match('/save|сохран|պահպ/u', $value) === 1) return 'save';
        if (preg_match('/share|подел|կիսվ/u', $value) === 1) return 'share';
        if (preg_match('/learn|discover|узна|տես|իմաց/u', $value) === 1) return 'discover';

        return 'other';
    }

    private function value(mixed $value, int $limit = 191): ?string
    {
        if (! is_string($value)) return null;

        $normalized = $this->normalize($value);

        return $normalized !== '' ? mb_substr($normalized, 0, $limit) : null;
    }

    private function text(mixed $value, int $limit): ?string
    {
        if (! is_string($value)) return null;

        $text = trim(preg_replace('/\s+/u', ' ', strip_tags($value)) ?? '');

        return $text !== '' ? mb_substr($text, 0, $limit) : null;
    }

    private function normalize(string $value): string
    {
        $value = mb_strtolower(trim($value));
        $value = preg_replace('/[^\pL\pN]+/u', ' ', $value) ?? '';
        $value = preg_replace('/\s+/u', ' ', $value) ?? '';

        return trim($value);
    }
}
