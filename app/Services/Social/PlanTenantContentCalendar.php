<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SmmDirectorRun;
use App\Models\SocialCampaignPlan;
use App\Models\SocialContentCalendarPlan;
use App\Models\SocialContentDraft;
use App\Models\SocialContentGenerationRun;
use App\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class PlanTenantContentCalendar
{
    public function __construct(
        private readonly BuildTenantScheduleIntelligence $scheduleIntelligence,
    ) {}

    public function plan(
        Tenant $tenant,
        bool $force = false,
        ?int $directorRunId = null,
        ?int $generationRunId = null,
    ): SocialContentCalendarPlan {
        $directorRun = SmmDirectorRun::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'completed')
            ->whereNotNull('result')
            ->when(
                $directorRunId !== null,
                fn ($query) => $query->whereKey($directorRunId),
            )
            ->latest('id')
            ->first();

        if (! $directorRun) {
            throw new RuntimeException('Run the SMM Director successfully before planning the calendar.');
        }

        $generationRun = SocialContentGenerationRun::query()
            ->where('tenant_id', $tenant->id)
            ->where('smm_director_run_id', $directorRun->id)
            ->where('status', 'completed')
            ->when(
                $generationRunId !== null,
                fn ($query) => $query->whereKey($generationRunId),
            )
            ->latest('id')
            ->first();

        if (! $generationRun) {
            throw new RuntimeException('Generate and review drafts before planning the calendar.');
        }

        $approvedDrafts = SocialContentDraft::query()
            ->where('tenant_id', $tenant->id)
            ->where('generation_run_id', $generationRun->id)
            ->where('status', 'approved')
            ->whereNull('archived_at')
            ->with('review')
            ->orderBy('id')
            ->get()
            ->unique('draft_group_uuid')
            ->sortBy(function (SocialContentDraft $draft): array {
                $source = is_array($draft->source_snapshot) ? $draft->source_snapshot : [];
                $direction = is_array($source['direction'] ?? null) ? $source['direction'] : [];

                return [
                    isset($direction['campaign_sequence']) ? 0 : 1,
                    (int) ($direction['campaign_sequence'] ?? PHP_INT_MAX),
                    (int) $draft->id,
                ];
            })
            ->values();

        if ($approvedDrafts->isEmpty()) {
            throw new RuntimeException('No Critic-approved drafts are available for the calendar.');
        }

        $guidance = is_array($directorRun->result['schedule_guidance'] ?? null)
            ? $directorRun->result['schedule_guidance']
            : [];

        $campaign = SocialCampaignPlan::query()
            ->where('tenant_id', $tenant->id)
            ->where('smm_director_run_id', $directorRun->id)
            ->where('status', 'active')
            ->withCount('items')
            ->latest('id')
            ->first();

        $directorRecommended = max(
            3,
            min(7, (int) ($guidance['recommended_posts_per_week'] ?? 3)),
        );

        $recommendedPerWeek = $campaign
            ? max(3, min(7, (int) $campaign->items_count))
            : $directorRecommended;

        $drafts = $approvedDrafts
            ->take(min($recommendedPerWeek, $approvedDrafts->count()))
            ->values();

        $draftIds = $drafts->pluck('id')->map('intval')->values()->all();

        $active = SocialContentCalendarPlan::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'active')
            ->latest('id')
            ->first();

        $activeHasArchivedItems = $active
            ? $active->items()->whereNotNull('calendar_archived_at')->exists()
            : false;

        if (! $force
            && $active
            && ! $activeHasArchivedItems
            && $active->smm_director_run_id === $directorRun->id
            && $active->generation_run_id === $generationRun->id
            && ($active->planning_snapshot['approved_draft_ids'] ?? []) === $draftIds) {
            return $active->load(['items.draft.review']);
        }

        $scheduleContext = $this->scheduleIntelligence->build($tenant, 120);

        $now = CarbonImmutable::now($tenant->timezone);
        $startsOn = $now->toDateString();
        $endsOn = $now->addDays(7)->toDateString();

        $slots = $this->slots(
            $now,
            $drafts,
            $scheduleContext,
            $tenant->timezone,
        );

        $confidence = $this->overallConfidence($slots);
        $learnedCount = collect($slots)->where('source', 'learned')->count();
        $baselineCount = count($slots) - $learnedCount;

        $rationale = $this->rationale(
            $drafts->count(),
            $recommendedPerWeek,
            $learnedCount,
            $baselineCount,
            $confidence,
        );

        return DB::transaction(function () use (
            $tenant,
            $directorRun,
            $generationRun,
            $active,
            $drafts,
            $draftIds,
            $slots,
            $scheduleContext,
            $guidance,
            $campaign,
            $directorRecommended,
            $recommendedPerWeek,
            $startsOn,
            $endsOn,
            $confidence,
            $rationale,
        ): SocialContentCalendarPlan {
            SocialContentCalendarPlan::query()
                ->where('tenant_id', $tenant->id)
                ->where('status', 'active')
                ->update([
                    'status' => 'superseded',
                    'updated_at' => now(),
                ]);

            $plan = SocialContentCalendarPlan::query()->create([
                'tenant_id' => $tenant->id,
                'smm_director_run_id' => $directorRun->id,
                'generation_run_id' => $generationRun->id,
                'status' => 'active',
                'timezone' => $tenant->timezone,
                'starts_on' => $startsOn,
                'ends_on' => $endsOn,
                'recommended_posts_per_week' => $recommendedPerWeek,
                'planned_items' => $drafts->count(),
                'confidence' => $confidence,
                'rationale' => $rationale,
                'evidence' => [
                    'director_run_id' => $directorRun->id,
                    'generation_run_id' => $generationRun->id,
                    'approved_draft_count' => $drafts->count(),
                    'recommended_posts_per_week' => $recommendedPerWeek,
                    'director_recommended_posts_per_week' => $directorRecommended,
                    'campaign_id' => $campaign?->id,
                    'campaign_uuid' => $campaign?->uuid,
                    'campaign_items' => $campaign?->items_count,
                    'learned_slots' => collect($slots)->where('source', 'learned')->count(),
                    'baseline_slots' => collect($slots)->where('source', 'baseline')->count(),
                ],
                'planning_snapshot' => [
                    'approved_draft_ids' => $draftIds,
                    'director_schedule_guidance' => $guidance,
                    'campaign' => $campaign ? [
                        'id' => $campaign->id,
                        'uuid' => $campaign->uuid,
                        'name' => $campaign->name,
                        'objective' => $campaign->objective,
                        'confidence' => $campaign->confidence,
                        'items' => $campaign->items_count,
                    ] : null,
                    'cadence_source' => $campaign ? 'campaign' : 'director',
                    'schedule_intelligence' => [
                        'ready' => $scheduleContext['ready'] ?? false,
                        'measured_media' => $scheduleContext['measured_media'] ?? 0,
                        'total_reach' => $scheduleContext['total_reach'] ?? 0,
                        'reliable_patterns' => array_slice(
                            is_array($scheduleContext['reliable_patterns'] ?? null)
                                ? $scheduleContext['reliable_patterns']
                                : [],
                            0,
                            20,
                        ),
                    ],
                    'previous_plan_id' => $active?->id,
                    'shadow_mode' => true,
                    'publishing_allowed' => false,
                ],
                'planned_at' => now(),
            ]);

            foreach ($drafts as $index => $draft) {
                $slot = $slots[$index];

                $plan->items()->create([
                    'tenant_id' => $tenant->id,
                    'social_content_draft_id' => $draft->id,
                    'sequence' => $index + 1,
                    'planned_for' => $slot['planned_for'],
                    'status' => 'suggested',
                    'slot_source' => $slot['source'],
                    'slot_confidence' => $slot['confidence'],
                    'rationale' => $slot['rationale'],
                    'evidence' => $slot['evidence'],
                ]);
            }

            return $plan->load(['items.draft.review']);
        });
    }

    /**
     * @param Collection<int,SocialContentDraft> $drafts
     * @param array<string,mixed> $scheduleContext
     * @return list<array{
     *   planned_for:CarbonImmutable,
     *   source:string,
     *   confidence:string,
     *   rationale:string,
     *   evidence:array<string,mixed>
     * }>
     */
    private function slots(
        CarbonImmutable $now,
        Collection $drafts,
        array $scheduleContext,
        string $timezone,
    ): array {
        $horizon = $now->addDays(7)->endOfDay();
        $patterns = collect([
            ...(is_array($scheduleContext['reliable_patterns'] ?? null)
                ? $scheduleContext['reliable_patterns']
                : []),
            ...(is_array($scheduleContext['provisional_patterns'] ?? null)
                ? $scheduleContext['provisional_patterns']
                : []),
        ]);

        $candidates = collect();

        foreach ($patterns as $pattern) {
            if (! is_array($pattern)
                || ! preg_match('/^([1-7])-(\\d{2})$/', (string) ($pattern['value'] ?? ''), $matches)) {
                continue;
            }

            $day = (int) $matches[1];
            $hour = (int) $matches[2];

            if ($hour < 8 || $hour > 22) {
                continue;
            }

            $daysAhead = ($day - $now->dayOfWeekIso + 7) % 7;
            $candidate = $now
                ->startOfDay()
                ->addDays($daysAhead)
                ->setTime($hour, 0);

            if ($candidate->lessThanOrEqualTo($now->addHour())) {
                $candidate = $candidate->addWeek();
            }

            if ($candidate->greaterThan($horizon)) {
                continue;
            }

            $candidates->push([
                'planned_for' => $candidate,
                'source' => 'learned',
                'pattern' => $pattern,
            ]);
        }

        // Baseline candidates guarantee enough safe, distinct future days.
        foreach (range(1, 7) as $offset) {
            $candidate = $now->startOfDay()->addDays($offset)->setTime(18, 0);

            if ($candidate->lessThanOrEqualTo($horizon)) {
                $candidates->push([
                    'planned_for' => $candidate,
                    'source' => 'baseline',
                    'pattern' => null,
                ]);
            }
        }

        $slots = [];
        $usedDates = [];
        $previousAt = $now;
        $draftCount = $drafts->count();

        foreach ($drafts->values() as $index => $draft) {
            $remaining = $draftCount - $index - 1;
            $format = in_array($draft->content_type, ['photo', 'carousel', 'story', 'story_video', 'reel'], true)
                ? $draft->content_type
                : 'photo';

            $eligible = $candidates
                ->filter(function (array $candidate) use (
                    $format,
                    $previousAt,
                    $usedDates,
                    $horizon,
                    $remaining,
                ): bool {
                    /** @var CarbonImmutable $at */
                    $at = $candidate['planned_for'];
                    $date = $at->toDateString();

                    if ($at->lessThanOrEqualTo($previousAt)
                        || isset($usedDates[$date])) {
                        return false;
                    }

                    $daysAfter = (int) $at
                        ->startOfDay()
                        ->diffInDays($horizon->startOfDay());

                    if ($daysAfter < $remaining) {
                        return false;
                    }

                    if ($candidate['source'] === 'baseline') {
                        return true;
                    }

                    $pattern = is_array($candidate['pattern'] ?? null)
                        ? $candidate['pattern']
                        : [];
                    $patternFormat = (string) ($pattern['format'] ?? '*');

                    return $patternFormat === '*' || $patternFormat === $format;
                })
                ->sort(function (array $left, array $right) use ($format): int {
                    $leftScore = $this->candidateScore($left, $format);
                    $rightScore = $this->candidateScore($right, $format);

                    if ($leftScore !== $rightScore) {
                        return $rightScore <=> $leftScore;
                    }

                    return $left['planned_for']->getTimestamp()
                        <=> $right['planned_for']->getTimestamp();
                })
                ->values();

            $selected = $eligible->first();

            if (! is_array($selected)) {
                throw new RuntimeException(
                    'Could not build enough distinct future calendar slots while preserving campaign order.',
                );
            }

            /** @var CarbonImmutable $plannedFor */
            $plannedFor = $selected['planned_for'];
            $usedDates[$plannedFor->toDateString()] = true;
            $previousAt = $plannedFor;

            if ($selected['source'] === 'baseline') {
                $slots[] = [
                    'planned_for' => $plannedFor,
                    'source' => 'baseline',
                    'confidence' => 'low',
                    'rationale' => 'Conservative baseline spacing is used because no stronger compatible timing signal is available for this campaign position.',
                    'evidence' => [
                        'baseline' => true,
                        'content_type' => $format,
                        'local_time' => $plannedFor->format('H:i'),
                        'timezone' => $timezone,
                    ],
                ];

                continue;
            }

            $pattern = is_array($selected['pattern'] ?? null)
                ? $selected['pattern']
                : [];
            $confidence = in_array(
                $pattern['confidence'] ?? null,
                ['low', 'medium', 'high'],
                true,
            ) ? (string) $pattern['confidence'] : 'low';
            $patternFormat = (string) ($pattern['format'] ?? '*');
            $specific = $patternFormat === $format;

            $slots[] = [
                'planned_for' => $plannedFor,
                'source' => 'learned',
                'confidence' => $confidence,
                'rationale' => sprintf(
                    'Uses a %s-confidence %s Instagram timing pattern for %s content in %s.',
                    $confidence,
                    $specific ? 'format-specific' : 'general',
                    $format,
                    $timezone,
                ),
                'evidence' => [
                    'dimension' => $pattern['dimension'] ?? 'posting_window',
                    'posting_window' => $pattern['value'] ?? null,
                    'pattern_format' => $patternFormat,
                    'content_type' => $format,
                    'sample_size' => $pattern['sample_size'] ?? 0,
                    'total_reach' => $pattern['total_reach'] ?? 0,
                    'average_reach' => $pattern['average_reach'] ?? 0,
                    'signal_score' => $pattern['signal_score'] ?? 0,
                    'confidence' => $confidence,
                ],
            ];
        }

        return $slots;
    }

    /** @param array<string,mixed> $candidate */
    private function candidateScore(array $candidate, string $format): int
    {
        if (($candidate['source'] ?? null) === 'baseline') {
            return 0;
        }

        $pattern = is_array($candidate['pattern'] ?? null)
            ? $candidate['pattern']
            : [];

        $confidenceScore = match ($pattern['confidence'] ?? 'low') {
            'high' => 300,
            'medium' => 200,
            default => 100,
        };

        $formatScore = ($pattern['format'] ?? '*') === $format ? 50 : 20;
        $signalScore = is_numeric($pattern['signal_score'] ?? null)
            ? min(40, (int) round(log10(max(1.0, (float) $pattern['signal_score'])) * 10))
            : 0;

        return $confidenceScore + $formatScore + $signalScore;
    }

    /** @param list<array<string,mixed>> $slots */
    private function overallConfidence(array $slots): string
    {
        if ($slots === []) {
            return 'low';
        }

        if (collect($slots)->contains(fn (array $slot): bool => $slot['source'] === 'baseline')) {
            return 'low';
        }

        $confidences = collect($slots)->pluck('confidence');

        if ($confidences->every(fn ($value): bool => $value === 'high')) {
            return 'high';
        }

        if ($confidences->every(fn ($value): bool => in_array($value, ['medium', 'high'], true))) {
            return 'medium';
        }

        return 'low';
    }

    private function rationale(
        int $planned,
        int $recommended,
        int $learned,
        int $baseline,
        string $confidence,
    ): string {
        $parts = [
            "Planned {$planned} Critic-approved draft".($planned === 1 ? '' : 's').
            " for the next 7 days.",
            "The active campaign/director cadence targets {$recommended} posts per week.",
        ];

        if ($planned < $recommended) {
            $parts[] = "Only {$planned} approved draft".($planned === 1 ? ' is' : 's are').
                ' currently available, so the calendar does not invent additional content.';
        }

        if ($learned > 0) {
            $parts[] = "{$learned} slot".($learned === 1 ? '' : 's').
                ' use measured Instagram posting-window evidence.';
        }

        if ($baseline > 0) {
            $parts[] = "{$baseline} slot".($baseline === 1 ? '' : 's').
                ' use conservative baseline spacing because reliable timing evidence is incomplete.';
        }

        $parts[] = "Overall schedule confidence is {$confidence}.";

        return implode(' ', $parts);
    }
}
