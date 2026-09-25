<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialContentCalendarItem;
use App\Models\SocialReelPlan;
use App\Models\SocialSourceAsset;
use App\Models\Tenant;
use App\Services\OpenAI\OpenAiStructuredResponsesClient;
use RuntimeException;

final class PlanTenantReel
{
    public function __construct(
        private readonly OpenAiStructuredResponsesClient $openai,
        private readonly BuildTenantReelIntelligence $intelligence,
        private readonly RecordTenantAgentDecision $decisions,
    ) {}

    public function plan(
        Tenant $tenant,
        SocialContentCalendarItem $calendarItem,
        bool $force = false,
    ): SocialReelPlan {
        $calendarItem->loadMissing('draft');
        $draft = $calendarItem->draft;

        if (! $draft || $draft->tenant_id !== $tenant->id) {
            throw new RuntimeException('Reel draft is unavailable for this tenant.');
        }

        if ($draft->content_type !== 'reel') {
            throw new RuntimeException('Only Reel drafts can be planned as Reels.');
        }

        if ($draft->status !== 'approved') {
            throw new RuntimeException('Only Critic-approved Reel drafts can be planned.');
        }

        $existing = SocialReelPlan::query()
            ->where('tenant_id', $tenant->id)
            ->where('calendar_item_id', $calendarItem->id)
            ->where('social_content_draft_id', $draft->id)
            ->first();

        if ($existing && ! $force) {
            return $existing->load('sourceAsset');
        }

        $candidates = SocialSourceAsset::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'active')
            ->where('asset_type', 'video')
            ->whereNotNull('duration_ms')
            ->latest('id')
            ->limit(80)
            ->get()
            ->filter(function (SocialSourceAsset $asset): bool {
                $metadata = is_array($asset->metadata) ? $asset->metadata : [];

                return is_array($metadata['video_profile'] ?? null)
                    && (int) ($asset->duration_ms ?? 0) >= 4000;
            })
            ->map(fn (SocialSourceAsset $asset): array => [
                'asset' => $asset,
                'score' => $this->candidateScore($asset, $draft),
            ])
            ->sortByDesc('score')
            ->take(12)
            ->values();

        if ($candidates->isEmpty()) {
            return SocialReelPlan::query()->updateOrCreate(
                [
                    'tenant_id' => $tenant->id,
                    'calendar_item_id' => $calendarItem->id,
                    'social_content_draft_id' => $draft->id,
                ],
                [
                    'source_asset_id' => null,
                    'status' => 'blocked_no_source_media',
                    'confidence' => 'low',
                    'blueprint' => null,
                    'rationale' => 'No analyzed tenant-owned source video is available for this Reel.',
                    'model' => null,
                    'planned_at' => now(),
                ],
            );
        }

        $source = is_array($draft->source_snapshot) ? $draft->source_snapshot : [];
        $businessFacts = is_array($source['business_facts'] ?? null)
            ? $source['business_facts']
            : [];

        $target = max(
            8,
            min(30, (int) config('social.openai.reels.target_seconds', 15)),
        );

        $candidatePayload = $candidates
            ->map(function (array $row): array {
                /** @var SocialSourceAsset $asset */
                $asset = $row['asset'];
                $metadata = is_array($asset->metadata) ? $asset->metadata : [];
                $profile = is_array($metadata['video_profile'] ?? null)
                    ? $metadata['video_profile']
                    : [];

                return [
                    'source_asset_id' => $asset->id,
                    'title' => $asset->title,
                    'alt_text' => $asset->alt_text,
                    'tags' => $asset->tags ?? [],
                    'duration_seconds' => $asset->duration_ms !== null
                        ? round($asset->duration_ms / 1000, 2)
                        : null,
                    'orientation' => $asset->orientation,
                    'video_profile' => $profile,
                    'prefilter_score' => $row['score'],
                ];
            })
            ->all();

        $model = (string) config(
            'social.openai.reels.planner_model',
            config('social.openai.director.model', 'gpt-5.6'),
        );

        $decoded = $this->openai->generate(
            'tenant_reel_plan',
            $this->schema(),
            $this->instructions(),
            [
                'business_facts' => $businessFacts,
                'approved_draft' => [
                    'language' => $draft->language,
                    'funnel_stage' => $draft->funnel_stage,
                    'target_audience' => $draft->target_audience,
                    'content_pillar' => $draft->content_pillar,
                    'angle' => $draft->angle,
                    'hook' => $draft->hook,
                    'headline' => $draft->headline,
                    'caption' => $draft->caption,
                    'cta' => $draft->cta,
                    'visual_brief' => $draft->visual_brief,
                ],
                'requested_target_seconds' => $target,
                'source_video_candidates' => $candidatePayload,
                'reel_intelligence' => $this->intelligence->build(
                    $tenant,
                    (int) config('social.openai.reels.learning_window_days', 120),
                ),
            ],
            $model,
            'medium',
            3600,
        );

        $selectedId = (int) ($decoded['source_asset_id'] ?? 0);
        $selected = $candidates
            ->first(fn (array $row): bool =>
                (int) $row['asset']->id === $selectedId
            );

        if (! is_array($selected)) {
            $selected = $candidates->first();
        }

        /** @var SocialSourceAsset $asset */
        $asset = $selected['asset'];

        $blueprint = $this->normalizeBlueprint(
            $decoded,
            $asset,
            $draft->hook,
            $draft->cta,
            $target,
        );

        $plan = SocialReelPlan::query()->updateOrCreate(
            [
                'tenant_id' => $tenant->id,
                'calendar_item_id' => $calendarItem->id,
                'social_content_draft_id' => $draft->id,
            ],
            [
                'source_asset_id' => $asset->id,
                'status' => 'planned',
                'confidence' => in_array(
                    $decoded['confidence'] ?? null,
                    ['low', 'medium', 'high'],
                    true,
                ) ? (string) $decoded['confidence'] : 'low',
                'blueprint' => $blueprint,
                'rationale' => mb_substr(
                    trim((string) ($decoded['rationale'] ?? '')),
                    0,
                    2500,
                ),
                'model' => mb_substr($model, 0, 100),
                'planned_at' => now(),
            ],
        );

        $this->decisions->record(
            tenant: $tenant,
            agent: 'reel_planner',
            decisionType: 'reel_blueprint',
            outcome: 'planned',
            confidence: (string) $plan->confidence,
            rationale: $plan->rationale,
            evidence: [
                'reel_plan_uuid' => $plan->uuid,
                'source_asset_id' => $asset->id,
                'source_profile' => $candidatePayload[
                    $candidates->search(fn (array $row): bool =>
                        (int) $row['asset']->id === (int) $asset->id
                    )
                ] ?? null,
                'blueprint' => $blueprint,
            ],
            context: [
                'draft_id' => $draft->id,
                'calendar_item_id' => $calendarItem->id,
                'requested_target_seconds' => $target,
            ],
            draftId: (int) $draft->id,
        );

        return $plan->load('sourceAsset');
    }

    private function candidateScore(
        SocialSourceAsset $asset,
        $draft,
    ): float {
        $metadata = is_array($asset->metadata) ? $asset->metadata : [];
        $profile = is_array($metadata['video_profile'] ?? null)
            ? $metadata['video_profile']
            : [];

        $score = 0.0;

        if ($asset->orientation === 'vertical') {
            $score += 25;
        } elseif ($asset->orientation === 'square') {
            $score += 10;
        }

        $duration = ($asset->duration_ms ?? 0) / 1000;
        if ($duration >= 8) {
            $score += 15;
        }
        if ($duration >= 15) {
            $score += 5;
        }

        $confidence = (string) ($profile['confidence'] ?? 'low');
        $score += match ($confidence) {
            'high' => 12,
            'medium' => 7,
            default => 2,
        };

        $draftTokens = $this->tokens(implode(' ', array_filter([
            $draft->content_pillar,
            $draft->angle,
            $draft->hook,
            $draft->headline,
            $draft->visual_brief,
        ])));

        $assetTokens = $this->tokens(implode(' ', array_filter([
            $asset->title,
            $asset->alt_text,
            implode(' ', is_array($asset->tags) ? $asset->tags : []),
            (string) ($profile['summary'] ?? ''),
            implode(' ', is_array($profile['tags'] ?? null) ? $profile['tags'] : []),
        ])));

        if ($draftTokens !== [] && $assetTokens !== []) {
            $intersection = count(array_intersect($draftTokens, $assetTokens));
            $union = count(array_unique([...$draftTokens, ...$assetTokens]));
            $score += $union > 0 ? ($intersection / $union) * 45 : 0;
        }

        return round($score, 3);
    }

    /** @return list<string> */
    private function tokens(string $text): array
    {
        $text = mb_strtolower(trim($text));
        preg_match_all('/[\pL\pN]{3,}/u', $text, $matches);

        return collect($matches[0] ?? [])
            ->unique()
            ->take(60)
            ->values()
            ->all();
    }

    /** @return array<string,mixed> */
    private function normalizeBlueprint(
        array $decoded,
        SocialSourceAsset $asset,
        ?string $fallbackOpening,
        ?string $fallbackClosing,
        int $target,
    ): array {
        $sourceDuration = max(4.0, ($asset->duration_ms ?? 0) / 1000);
        $segments = collect(
            is_array($decoded['segments'] ?? null)
                ? $decoded['segments']
                : [],
        )
            ->filter('is_array')
            ->map(function (array $segment) use ($sourceDuration): ?array {
                $start = is_numeric($segment['start_seconds'] ?? null)
                    ? max(0.0, (float) $segment['start_seconds'])
                    : null;
                $duration = is_numeric($segment['duration_seconds'] ?? null)
                    ? max(1.0, min(8.0, (float) $segment['duration_seconds']))
                    : null;

                if ($start === null || $duration === null || $start >= $sourceDuration) {
                    return null;
                }

                $duration = min($duration, $sourceDuration - $start);

                return [
                    'start_seconds' => round($start, 2),
                    'duration_seconds' => round(max(0.75, $duration), 2),
                    'role' => in_array(
                        $segment['role'] ?? null,
                        ['opening', 'discovery', 'detail', 'close'],
                        true,
                    ) ? (string) $segment['role'] : 'discovery',
                ];
            })
            ->filter()
            ->sortBy('start_seconds')
            ->values();

        $valid = collect();
        $lastEnd = -1.0;

        foreach ($segments as $segment) {
            $start = (float) $segment['start_seconds'];
            $end = $start + (float) $segment['duration_seconds'];

            if ($start < $lastEnd - 0.05) {
                continue;
            }

            $valid->push($segment);
            $lastEnd = $end;

            if ($valid->count() >= 4) {
                break;
            }
        }

        if ($valid->count() < 2) {
            $valid = collect($this->fallbackSegments($sourceDuration, $target));
        }

        $total = (float) $valid->sum('duration_seconds');

        return [
            'target_duration_seconds' => (int) round(min(30, max(4, $total))),
            'pacing' => in_array(
                $decoded['pacing'] ?? null,
                ['calm', 'balanced', 'fast'],
                true,
            ) ? (string) $decoded['pacing'] : 'balanced',
            'hook_style' => in_array(
                $decoded['hook_style'] ?? null,
                ['curiosity', 'contrast', 'utility', 'story', 'direct'],
                true,
            ) ? (string) $decoded['hook_style'] : 'direct',
            'opening_text' => mb_substr(
                trim((string) ($decoded['opening_text'] ?? $fallbackOpening ?? '')),
                0,
                90,
            ),
            'closing_text' => mb_substr(
                trim((string) ($decoded['closing_text'] ?? $fallbackClosing ?? '')),
                0,
                90,
            ),
            'segments' => $valid->values()->all(),
            'source_asset_id' => $asset->id,
            'source_duration_seconds' => round($sourceDuration, 2),
            'builder' => 'ffmpeg_structured_edit',
        ];
    }

    /** @return list<array<string,mixed>> */
    private function fallbackSegments(float $sourceDuration, int $target): array
    {
        $target = max(4, min($target, (int) floor($sourceDuration)));
        $count = $target >= 12 ? 3 : 2;
        $duration = max(1.5, min(6.0, $target / $count));
        $maxStart = max(0.0, $sourceDuration - $duration);
        $starts = $count === 3
            ? [0.0, $maxStart * 0.48, $maxStart]
            : [0.0, $maxStart];

        return array_map(
            static fn (float $start, int $index): array => [
                'start_seconds' => round($start, 2),
                'duration_seconds' => round(
                    min($duration, $sourceDuration - $start),
                    2,
                ),
                'role' => $index === 0
                    ? 'opening'
                    : ($index === count($starts) - 1 ? 'close' : 'discovery'),
            ],
            $starts,
            array_keys($starts),
        );
    }

    /** @return array<string,mixed> */
    private function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'source_asset_id' => ['type' => 'integer'],
                'confidence' => [
                    'type' => 'string',
                    'enum' => ['low', 'medium', 'high'],
                ],
                'target_duration_seconds' => [
                    'type' => 'integer',
                    'minimum' => 4,
                    'maximum' => 30,
                ],
                'pacing' => [
                    'type' => 'string',
                    'enum' => ['calm', 'balanced', 'fast'],
                ],
                'hook_style' => [
                    'type' => 'string',
                    'enum' => ['curiosity', 'contrast', 'utility', 'story', 'direct'],
                ],
                'opening_text' => ['type' => 'string'],
                'closing_text' => ['type' => 'string'],
                'segments' => [
                    'type' => 'array',
                    'minItems' => 2,
                    'maxItems' => 4,
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'start_seconds' => ['type' => 'number'],
                            'duration_seconds' => ['type' => 'number'],
                            'role' => [
                                'type' => 'string',
                                'enum' => ['opening', 'discovery', 'detail', 'close'],
                            ],
                        ],
                        'required' => [
                            'start_seconds',
                            'duration_seconds',
                            'role',
                        ],
                        'additionalProperties' => false,
                    ],
                ],
                'rationale' => ['type' => 'string'],
            ],
            'required' => [
                'source_asset_id',
                'confidence',
                'target_duration_seconds',
                'pacing',
                'hook_style',
                'opening_text',
                'closing_text',
                'segments',
                'rationale',
            ],
            'additionalProperties' => false,
        ];
    }

    private function instructions(): string
    {
        return <<<'PROMPT'
Act as a senior organic Instagram Reel editor for one isolated business tenant.

Choose exactly ONE supplied tenant-owned source video and create a practical FFmpeg edit blueprint for the approved Reel draft.

Rules:
- source_asset_id must be one of the supplied source_video_candidates.
- Use only visible/descriptive source-video metadata for source selection.
- The approved draft and business_facts are the only authority for public text and business claims.
- Never invent exact shots, products, places, landmarks, people, actions, dialogue, events, prices, availability, reviews, awards or other facts not supplied.
- Create 2 to 4 non-overlapping segments from the SAME selected source video.
- Every segment must stay inside that video's duration.
- Total edited duration should be close to requested_target_seconds and no more than 30 seconds.
- opening_text and closing_text must be short, native-sounding in the draft language, and grounded in the already-approved draft.
- Use medium/high-confidence reel_intelligence when it fits the source and strategy; low-confidence patterns are exploratory only.
- Prefer tenant-owned real footage that semantically matches the approved draft.
- Do not add external music. Source audio may be preserved later when technically available.
- Return only the requested structured plan.
PROMPT;
    }
}
