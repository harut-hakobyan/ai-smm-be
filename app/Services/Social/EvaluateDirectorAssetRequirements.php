<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SmmDirectorRun;
use App\Models\SocialAssetRequest;
use App\Models\SocialAutopilotRun;
use App\Models\SocialAutopilotStep;
use App\Models\SocialSourceAsset;
use App\Models\Tenant;

final class EvaluateDirectorAssetRequirements
{
    public function __construct(
        private readonly DirectorAssetRequestMatcher $matcher,
        private readonly TrackAgentActivity $activity,
    ) {}

    /** @return array<string,mixed> */
    public function evaluate(
        Tenant $tenant,
        SocialAutopilotRun $autopilotRun,
        SocialAutopilotStep $step,
        SmmDirectorRun $directorRun,
    ): array {
        $requirements = $this->requirements($directorRun);
        if ($requirements === []) {
            return [
                'status' => 'ready',
                'required' => 0,
                'waiting' => 0,
                'matched_existing' => 0,
            ];
        }

        $assets = SocialSourceAsset::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'active')
            ->where('ai_enabled', true)
            ->get();

        $waiting = [];
        $matchedExisting = 0;

        foreach ($requirements as $requirement) {
            $matches = $assets
                ->where('asset_type', $requirement['asset_type'])
                ->filter(fn (SocialSourceAsset $asset): bool =>
                    $this->matcher->matchesRequirement(
                        $asset,
                        $requirement['subject'],
                        $requirement['match_terms'],
                    )
                )
                ->take($requirement['quantity'])
                ->values();

            if ($matches->count() >= $requirement['quantity']) {
                $matchedExisting += $requirement['quantity'];
                continue;
            }

            $request = SocialAssetRequest::query()->firstOrCreate(
                [
                    'tenant_id' => $tenant->id,
                    'social_autopilot_run_id' => $autopilotRun->id,
                    'smm_director_run_id' => $directorRun->id,
                    'asset_type' => $requirement['asset_type'],
                    'subject' => $requirement['subject'],
                ],
                [
                    'status' => 'waiting',
                    'quantity' => $requirement['quantity'],
                    'rationale' => $requirement['rationale'],
                    'match_terms' => $requirement['match_terms'],
                    'strategy_context' => [
                        'recommendation_index' => $requirement['recommendation_index'],
                        'content_type' => $requirement['content_type'],
                        'angle' => $requirement['angle'],
                    ],
                    'fulfilled_asset_ids' => $matches->pluck('id')->map(
                        static fn ($id): int => (int) $id,
                    )->all(),
                    'requested_at' => now(),
                ],
            );

            if ($request->wasRecentlyCreated) {
                $this->activity->record(
                    $tenant,
                    $autopilotRun,
                    $step,
                    'director',
                    'asset_requested',
                    'Director requested media',
                    sprintf(
                        'Need %d %s asset(s) showing “%s” before this strategy can continue.',
                        $request->quantity,
                        $request->asset_type,
                        $request->subject,
                    ),
                    ['strategy' => $request->strategy_context ?? []],
                    ['asset_request_id' => $request->id],
                    ['handoff_to' => 'human', 'asset_request_id' => $request->id],
                );
            }

            $waiting[] = $this->row($request);
        }

        if ($waiting !== []) {
            return [
                '_step_status' => 'waiting_for_asset',
                'status' => 'waiting_for_asset',
                'required' => count($requirements),
                'waiting' => count($waiting),
                'matched_existing' => $matchedExisting,
                'asset_requests' => $waiting,
            ];
        }

        return [
            'status' => 'ready',
            'required' => count($requirements),
            'waiting' => 0,
            'matched_existing' => $matchedExisting,
        ];
    }

    /** @return array<int,array<string,mixed>> */
    private function requirements(SmmDirectorRun $run): array
    {
        $recommendations = is_array($run->result['recommendations'] ?? null)
            ? $run->result['recommendations']
            : [];
        $rows = [];

        foreach ($recommendations as $index => $recommendation) {
            if (! is_array($recommendation)) {
                continue;
            }

            $required = is_array($recommendation['required_media'] ?? null)
                ? $recommendation['required_media']
                : [];

            foreach ($required as $item) {
                if (! is_array($item)) {
                    continue;
                }

                $subject = trim((string) ($item['subject'] ?? ''));
                if ($subject === '') {
                    continue;
                }

                $rows[] = [
                    'recommendation_index' => (int) $index,
                    'content_type' => (string) ($recommendation['content_type'] ?? 'photo'),
                    'angle' => (string) ($recommendation['angle'] ?? ''),
                    'subject' => mb_substr($subject, 0, 191),
                    'asset_type' => in_array($item['asset_type'] ?? null, ['image', 'video'], true)
                        ? (string) $item['asset_type']
                        : 'image',
                    'quantity' => max(1, min(4, (int) ($item['min_count'] ?? 1))),
                    'rationale' => mb_substr(trim((string) ($item['rationale'] ?? '')), 0, 2000),
                    'match_terms' => collect(is_array($item['match_terms'] ?? null)
                        ? $item['match_terms']
                        : [])
                        ->filter(static fn ($value): bool => is_string($value) && trim($value) !== '')
                        ->map(static fn (string $value): string => mb_substr(trim($value), 0, 80))
                        ->unique()
                        ->take(8)
                        ->values()
                        ->all(),
                ];
            }
        }

        return $rows;
    }

    /** @return array<string,mixed> */
    private function row(SocialAssetRequest $request): array
    {
        return [
            'id' => $request->id,
            'uuid' => $request->uuid,
            'status' => $request->status,
            'asset_type' => $request->asset_type,
            'subject' => $request->subject,
            'quantity' => $request->quantity,
            'rationale' => $request->rationale,
            'match_terms' => $request->match_terms ?? [],
            'fulfilled_asset_ids' => $request->fulfilled_asset_ids ?? [],
        ];
    }
}
