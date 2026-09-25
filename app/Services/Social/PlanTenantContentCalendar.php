<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SmmDirectorRun;
use App\Models\SocialCampaignPlan;
use App\Models\SocialContentCalendarPlan;
use App\Models\SocialContentDraft;
use App\Models\SocialContentGenerationRun;
use App\Models\SocialLearningPattern;
use App\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class PlanTenantContentCalendar
{
    public function plan(Tenant $tenant, bool $force = false): SocialContentCalendarPlan
    {
        $directorRun = SmmDirectorRun::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'completed')
            ->whereNotNull('result')
            ->latest('id')
            ->first();

        if (! $directorRun) {
            throw new RuntimeException('Run the SMM Director successfully before planning the calendar.');
        }

        $generationRun = SocialContentGenerationRun::query()
            ->where('tenant_id', $tenant->id)
            ->where('smm_director_run_id', $directorRun->id)
            ->where('status', 'completed')
            ->latest('id')
            ->first();

        if (! $generationRun) {
            throw new RuntimeException('Generate and review drafts before planning the calendar.');
        }

        $approvedDrafts = SocialContentDraft::query()
            ->where('tenant_id', $tenant->id)
            ->where('generation_run_id', $generationRun->id)
            ->where('status', 'approved')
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

        if (! $force
            && $active
            && $active->smm_director_run_id === $directorRun->id
            && $active->generation_run_id === $generationRun->id
            && ($active->planning_snapshot['approved_draft_ids'] ?? []) === $draftIds) {
            return $active->load(['items.draft.review']);
        }

        $patterns = SocialLearningPattern::query()
            ->where('tenant_id', $tenant->id)
            ->where('platform', 'instagram')
            ->where('dimension', 'posting_window')
            ->orderByRaw("CASE confidence WHEN 'high' THEN 3 WHEN 'medium' THEN 2 ELSE 1 END DESC")
            ->orderByDesc('signal_score')
            ->get();

        $now = CarbonImmutable::now($tenant->timezone);
        $startsOn = $now->toDateString();
        $endsOn = $now->addDays(7)->toDateString();

        $slots = $this->slots(
            $now,
            $drafts->count(),
            $patterns,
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
            $patterns,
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
                    'posting_window_patterns' => $patterns
                        ->take(20)
                        ->map(static fn (SocialLearningPattern $pattern): array => [
                            'id' => $pattern->id,
                            'value' => $pattern->value,
                            'sample_size' => $pattern->sample_size,
                            'average_reach' => $pattern->average_reach,
                            'signal_score' => $pattern->signal_score,
                            'confidence' => $pattern->confidence,
                        ])
                        ->values()
                        ->all(),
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
     * @param Collection<int,SocialLearningPattern> $patterns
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
        int $count,
        Collection $patterns,
        string $timezone,
    ): array {
        $slots = [];
        $usedKeys = [];
        $usedDates = [];

        foreach ($patterns as $pattern) {
            if (count($slots) >= $count) {
                break;
            }

            if (! preg_match('/^([1-7])-(\d{2})$/', (string) $pattern->value, $matches)) {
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

            if ($candidate->greaterThan($now->addDays(7))) {
                continue;
            }

            $key = $candidate->format('Y-m-d H:i');
            $date = $candidate->toDateString();

            if (isset($usedKeys[$key]) || isset($usedDates[$date])) {
                continue;
            }

            $usedKeys[$key] = true;
            $usedDates[$date] = true;

            $slots[] = [
                'planned_for' => $candidate,
                'source' => 'learned',
                'confidence' => in_array($pattern->confidence, ['low', 'medium', 'high'], true)
                    ? $pattern->confidence
                    : 'low',
                'rationale' => sprintf(
                    'Uses the %s-confidence learned Instagram posting window %s in %s.',
                    $pattern->confidence,
                    $pattern->value,
                    $timezone,
                ),
                'evidence' => [
                    'learning_pattern_id' => $pattern->id,
                    'posting_window' => $pattern->value,
                    'sample_size' => $pattern->sample_size,
                    'average_reach' => $pattern->average_reach,
                    'signal_score' => $pattern->signal_score,
                    'confidence' => $pattern->confidence,
                ],
            ];
        }

        $remaining = $count - count($slots);

        if ($remaining > 0) {
            $offsets = $this->baselineOffsets($remaining);

            foreach ($offsets as $offset) {
                $candidate = $now->startOfDay()->addDays($offset)->setTime(18, 0);

                while (isset($usedDates[$candidate->toDateString()])
                    && $candidate->lessThan($now->addDays(7))) {
                    $candidate = $candidate->addDay();
                }

                if ($candidate->lessThanOrEqualTo($now->addHour())) {
                    $candidate = $candidate->addDay();
                }

                if ($candidate->greaterThan($now->addDays(7))) {
                    continue;
                }

                $key = $candidate->format('Y-m-d H:i');
                $date = $candidate->toDateString();

                if (isset($usedKeys[$key]) || isset($usedDates[$date])) {
                    continue;
                }

                $usedKeys[$key] = true;
                $usedDates[$date] = true;

                $slots[] = [
                    'planned_for' => $candidate,
                    'source' => 'baseline',
                    'confidence' => 'low',
                    'rationale' => 'Baseline spacing is used because there is not enough reliable learned timing evidence for this slot.',
                    'evidence' => [
                        'baseline' => true,
                        'local_time' => '18:00',
                        'timezone' => $timezone,
                    ],
                ];
            }
        }

        usort(
            $slots,
            static fn (array $a, array $b): int =>
                $a['planned_for']->getTimestamp() <=> $b['planned_for']->getTimestamp(),
        );

        if (count($slots) !== $count) {
            throw new RuntimeException('Could not build enough distinct future calendar slots.');
        }

        return $slots;
    }

    /** @return list<int> */
    private function baselineOffsets(int $count): array
    {
        $offsets = [];

        for ($index = 0; $index < $count; $index++) {
            $offset = (int) round((($index + 1) * 7) / ($count + 1));
            $offsets[] = max(1, min(7, $offset));
        }

        return array_values(array_unique($offsets));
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
