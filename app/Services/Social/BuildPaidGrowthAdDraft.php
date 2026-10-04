<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\BusinessKnowledgeItem;
use App\Models\MetaAdsConnection;
use App\Models\PaidGrowthAdDraft;
use App\Models\PaidGrowthPlanItem;
use App\Models\SocialSourceAsset;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use RuntimeException;

final class BuildPaidGrowthAdDraft
{
    public function build(
        Tenant $tenant,
        PaidGrowthPlanItem $item,
        ?User $createdBy = null,
    ): PaidGrowthAdDraft {
        if ((int) $item->tenant_id !== (int) $tenant->id) {
            throw new RuntimeException(
                'Paid Growth plan item does not belong to this tenant.',
            );
        }

        $plan = $item->plan()->firstOrFail();

        if ($plan->status !== 'active') {
            throw new RuntimeException(
                'Only an active Paid Growth plan can create new ad drafts.',
            );
        }

        $adDirector = data_get($item->audience_constraints, 'ad_director');
        $adDirectorDecision = is_array($adDirector)
            ? (string) ($adDirector['decision'] ?? '')
            : '';
        $adDirectorAllowsDraft = is_array($adDirector)
            && ($adDirector['gate']['ad_draft_allowed'] ?? false) === true
            && in_array($adDirectorDecision, ['run', 'test'], true);

        if (! $adDirectorAllowsDraft) {
            throw new RuntimeException(
                'Ad Director does not allow a new ad draft for this plan item. Resolve the Director decision first.',
            );
        }

        $verifiedProduct = $this->verifiedProduct(
            $tenant,
            (string) $item->product_name,
        );

        if (! $verifiedProduct) {
            throw new RuntimeException(
                'The Paid Growth product is no longer verified in Business Knowledge.',
            );
        }

        $connection = MetaAdsConnection::query()
            ->where('tenant_id', $tenant->id)
            ->first();

        $metaCapabilities = is_array($connection?->capabilities)
            ? $connection->capabilities
            : [];

        $metaReady = $connection?->status === 'active'
            && filled($connection->selected_ad_account_id)
            && ($metaCapabilities['required_permissions_ready'] ?? false) === true;

        $requestedAssetIds = collect($item->creative_asset_ids ?? [])
            ->filter(static fn ($id): bool => is_numeric($id))
            ->map(static fn ($id): int => (int) $id)
            ->filter(static fn (int $id): bool => $id > 0)
            ->unique()
            ->values();

        $assets = SocialSourceAsset::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'active')
            ->where('ai_enabled', true)
            ->whereIn('id', $requestedAssetIds->all())
            ->get();

        $realMediaReady = $requestedAssetIds->isNotEmpty()
            && $assets->count() === $requestedAssetIds->count();

        $dailyBudget = is_numeric($item->suggested_daily_budget)
            ? round((float) $item->suggested_daily_budget, 2)
            : null;

        $guardrail = is_numeric($plan->max_daily_budget_guardrail)
            ? round((float) $plan->max_daily_budget_guardrail, 2)
            : null;

        if ($dailyBudget !== null
            && $guardrail !== null
            && $dailyBudget > $guardrail + 0.0001) {
            throw new RuntimeException(
                'Paid Growth item budget exceeds the approved plan guardrail.',
            );
        }

        $budgetReady = $dailyBudget !== null
            && $dailyBudget > 0
            && $guardrail !== null
            && $guardrail > 0
            && $dailyBudget <= $guardrail;

        $audienceType = (string) $item->audience_type;
        $audienceRequirement = $this->audienceRequirement($audienceType);
        $audienceCapabilityReady = $audienceRequirement === null;

        $creativeActorRequirement = $item->destination === 'instagram_dm'
            ? 'verified_page_and_instagram_actor'
            : 'verified_page_actor';

        $destinationRequirement = $this->destinationRequirement(
            (string) $item->destination,
            (string) $item->optimization_goal,
        );

        $assetCapabilities = is_array($connection?->asset_capabilities)
            ? $connection->asset_capabilities
            : [];

        $creativeActorReady = filled($connection?->selected_page_id)
            && (
                $item->destination !== 'instagram_dm'
                || filled($connection?->selected_instagram_actor_id)
            );

        $destinationCapabilityReady = $destinationRequirement === null
            || (
                $destinationRequirement === 'verified_meta_pixel_or_dataset'
                && filled($connection?->selected_pixel_id)
                && ($assetCapabilities['pixel_ready'] ?? false) === true
            );

        $readiness = [
            'meta_account_verified' => $metaReady,
            'verified_product' => true,
            'real_tenant_media' => $realMediaReady,
            'budget_guardrail_ready' => $budgetReady,
            'commercial_audience_only' => true,
            'sensitive_targeting_forbidden' => true,
            'audience_capability_ready' => $audienceCapabilityReady,
            'audience_capability_required' => $audienceRequirement,
            'creative_actor_ready' => $creativeActorReady,
            'creative_actor_required' => $creativeActorRequirement,
            'destination_capability_ready' => $destinationCapabilityReady,
            'destination_capability_required' => $destinationRequirement,
            'ad_director_reviewed' => true,
            'ad_director_decision' => $adDirectorDecision,
            'ad_director_allows_ad_draft' => true,
            'human_approval' => false,
            'approval_locked' => false,
            'execution_build_ready' => false,
            'real_money_execution_allowed' => false,
        ];

        $version = (int) PaidGrowthAdDraft::query()
            ->where('tenant_id', $tenant->id)
            ->where('paid_growth_plan_item_id', $item->id)
            ->max('version') + 1;

        $objectiveIntent = $this->objectiveIntent(
            (string) $item->commercial_goal,
            (string) $item->optimization_goal,
        );

        $draft = PaidGrowthAdDraft::query()->create([
            'tenant_id' => $tenant->id,
            'paid_growth_plan_id' => $plan->id,
            'paid_growth_plan_item_id' => $item->id,
            'created_by_user_id' => $createdBy?->id,
            'status' => 'draft',
            'version' => max(1, $version),
            'objective_intent' => $objectiveIntent,
            'destination' => $item->destination,
            'currency' => $plan->currency,
            'daily_budget' => $dailyBudget,
            'selected_ad_account_id' => $connection?->selected_ad_account_id,
            'commercial_snapshot' => [
                'product_key' => $item->product_key,
                'product_name' => $item->product_name,
                'verified_product_id' => $verifiedProduct->id,
                'commercial_goal' => $item->commercial_goal,
                'primary_kpi' => $item->primary_kpi,
                'revenue_opportunity_id' => $item->revenue_opportunity_id,
                'market_opportunity_uuid' => $item->market_opportunity_uuid,
                'priority_score' => $item->priority_score,
                'confidence' => $item->confidence,
                'plan_uuid' => $plan->uuid,
                'plan_item_id' => $item->id,
                'ad_director' => [
                    'decision' => $adDirectorDecision,
                    'director_score' => $adDirector['director_score'] ?? null,
                    'reason' => $adDirector['reason'] ?? null,
                    'gate' => $adDirector['gate'] ?? [],
                ],
            ],
            'targeting_snapshot' => [
                'audience_type' => $audienceType,
                'audience_hypothesis' => $item->audience_hypothesis,
                'geography' => $item->audience_constraints['geography'] ?? [],
                'exclusions' => $item->audience_constraints['exclusions'] ?? [],
                'commercial_segment_only' => true,
                'named_person_targeting_forbidden' => true,
                'sensitive_traits_forbidden' => true,
                'required_capability' => $audienceRequirement,
            ],
            'creative_snapshot' => [
                'source_asset_ids' => $assets->pluck('id')->values()->all(),
                'requested_source_asset_ids' => $requestedAssetIds->all(),
                'creative_direction' => $item->creative_direction,
                'product_name' => $item->product_name,
                'assets' => $this->assetRows($assets),
                'real_media_only' => true,
            ],
            'meta_payload_preview' => [
                'api_call_allowed' => false,
                'resolved_execution_assets' => [
                    'page_id' => $connection?->selected_page_id,
                    'instagram_actor_id' => $connection?->selected_instagram_actor_id,
                    'pixel_id' => $connection?->selected_pixel_id,
                ],
                'campaign' => [
                    'objective_intent' => $objectiveIntent,
                    'future_status' => 'PAUSED',
                    'special_ad_categories' => [],
                ],
                'ad_set' => [
                    'audience_type' => $audienceType,
                    'geography' => $item->audience_constraints['geography'] ?? [],
                    'optimization_intent' => $item->optimization_goal,
                    'destination' => $item->destination,
                    'daily_budget' => $dailyBudget,
                    'currency' => $plan->currency,
                    'future_status' => 'PAUSED',
                ],
                'creative' => [
                    'source_asset_ids' => $assets->pluck('id')->values()->all(),
                    'creative_direction' => $item->creative_direction,
                    'copy_generation_required' => true,
                    'page_or_instagram_actor_required' => true,
                    'future_status' => 'PAUSED',
                ],
                'missing_execution_resolution' => array_values(array_filter([
                    ! $metaReady ? 'verified_meta_ad_account' : null,
                    ! $realMediaReady ? 'matching_real_media' : null,
                    ! $budgetReady ? 'positive_budget_within_guardrail' : null,
                    $audienceRequirement,
                    $creativeActorRequirement,
                    $destinationRequirement,
                    'approved_ad_copy',
                    'current_meta_api_payload_mapping',
                ])),
            ],
            'readiness' => $readiness,
            'safety_constraints' => [
                'planning_snapshot_only' => true,
                'immutable_after_creation' => true,
                'requires_human_approval' => true,
                'execution_endpoint_exists' => false,
                'real_money_execution_allowed' => false,
                'future_meta_objects_must_start_paused' => true,
                'verified_tenant_product_required' => true,
                'real_tenant_media_required' => true,
                'budget_guardrail_enforced_server_side' => true,
                'sensitive_targeting_forbidden' => true,
                'named_person_targeting_forbidden' => true,
                'cross_tenant_private_data_forbidden' => true,
                'ad_director_review_required' => true,
                'ad_director_decision' => $adDirectorDecision,
                'ad_director_allows_ad_draft' => true,
                'ad_director_real_money_activation_allowed' => false,
            ],
            'expires_at' => now()->addDays(14),
        ]);

        return $draft->load(['item', 'createdBy', 'approvedBy', 'rejectedBy']);
    }

    private function verifiedProduct(
        Tenant $tenant,
        string $productName,
    ): ?BusinessKnowledgeItem {
        $needle = mb_strtolower(trim($productName));

        if ($needle === '') {
            return null;
        }

        return BusinessKnowledgeItem::query()
            ->where('tenant_id', $tenant->id)
            ->where('active', true)
            ->whereNotNull('verified_at')
            ->whereIn('kind', ['product', 'service'])
            ->get()
            ->first(static function (BusinessKnowledgeItem $item) use ($needle): bool {
                $title = mb_strtolower(trim((string) $item->title));

                return $title === $needle
                    || str_contains($title, $needle)
                    || str_contains($needle, $title);
            });
    }

    private function audienceRequirement(string $audienceType): ?string
    {
        return match ($audienceType) {
            'warm_engagement' => 'meta_engagement_custom_audience',
            'website_retargeting' => 'verified_meta_pixel_or_dataset',
            'customer_repeat' => 'lawful_customer_custom_audience',
            'customer_seed_expansion' => 'lawful_seed_and_meta_expansion',
            default => null,
        };
    }

    private function destinationRequirement(
        string $destination,
        string $optimizationGoal,
    ): ?string {
        if (in_array($destination, ['website', 'landing_page'], true)
            && in_array($optimizationGoal, ['purchase', 'conversion'], true)) {
            return 'verified_meta_pixel_or_dataset';
        }

        return null;
    }

    private function objectiveIntent(
        string $commercialGoal,
        string $optimizationGoal,
    ): string {
        if ($optimizationGoal === 'messaging_conversation'
            || $commercialGoal === 'qualified_dm') {
            return 'messages';
        }

        if (in_array(
            $commercialGoal,
            ['direct_order', 'website_order', 'repeat_order', 'upsell'],
            true,
        )) {
            return 'sales';
        }

        return 'discovery';
    }

    /** @param Collection<int,SocialSourceAsset> $assets */
    private function assetRows(Collection $assets): array
    {
        return $assets->map(static function (SocialSourceAsset $asset): array {
            $metadata = is_array($asset->metadata) ? $asset->metadata : [];
            $image = is_array($metadata['image_profile'] ?? null)
                ? $metadata['image_profile']
                : [];
            $video = is_array($metadata['video_profile'] ?? null)
                ? $metadata['video_profile']
                : [];

            return [
                'id' => $asset->id,
                'uuid' => $asset->uuid,
                'asset_type' => $asset->asset_type,
                'title' => $asset->title,
                'orientation' => $asset->orientation,
                'summary' => $image['summary'] ?? $video['summary'] ?? null,
                'domain_summary' => $image['domain_summary']
                    ?? $video['domain_summary']
                    ?? null,
                'profile_confidence' => $image['confidence']
                    ?? $video['confidence']
                    ?? null,
            ];
        })->values()->all();
    }
}
