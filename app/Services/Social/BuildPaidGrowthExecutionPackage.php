<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\BusinessProfile;
use App\Models\MetaAdsConnection;
use App\Models\PaidGrowthAdDraft;
use App\Models\PaidGrowthExecutionPackage;
use App\Models\Tenant;
use App\Models\User;
use App\Services\OpenAI\OpenAiStructuredResponsesClient;
use Illuminate\Support\Str;
use RuntimeException;

final class BuildPaidGrowthExecutionPackage
{
    public function __construct(
        private readonly OpenAiStructuredResponsesClient $openai,
    ) {}

    public function build(
        Tenant $tenant,
        PaidGrowthAdDraft $draft,
        ?User $createdBy = null,
    ): PaidGrowthExecutionPackage {
        if ((int) $draft->tenant_id !== (int) $tenant->id) {
            throw new RuntimeException(
                'Paid Growth ad draft does not belong to this tenant.',
            );
        }

        if ($draft->status !== 'approved' || ! $draft->approved_at) {
            throw new RuntimeException(
                'Approve the immutable ad strategy draft before building an execution package.',
            );
        }

        if ($draft->expires_at?->isPast()) {
            throw new RuntimeException(
                'The approved ad draft expired. Create and approve a fresh draft first.',
            );
        }

        $draftReadiness = is_array($draft->readiness)
            ? $draft->readiness
            : [];

        if (($draftReadiness['execution_build_ready'] ?? false) !== true) {
            throw new RuntimeException(
                'The approved ad draft is still blocked by unresolved Meta capabilities.',
            );
        }

        $connection = MetaAdsConnection::query()
            ->where('tenant_id', $tenant->id)
            ->first();

        if (! $connection
            || $connection->status !== 'active'
            || ! filled($connection->selected_ad_account_id)
            || ! filled($connection->selected_page_id)) {
            throw new RuntimeException(
                'A verified Meta ad account and Page are required before building execution payloads.',
            );
        }

        $destination = (string) $draft->destination;
        $needsInstagram = $destination === 'instagram_dm';
        $needsPixel = in_array($destination, ['website', 'landing_page'], true)
            && in_array(
                (string) ($draft->meta_payload_preview['ad_set']['optimization_intent'] ?? ''),
                ['purchase', 'conversion'],
                true,
            );

        if ($needsInstagram && ! filled($connection->selected_instagram_actor_id)) {
            throw new RuntimeException(
                'Instagram Direct execution requires a verified linked Instagram professional actor.',
            );
        }

        if ($needsPixel && ! filled($connection->selected_pixel_id)) {
            throw new RuntimeException(
                'Website conversion execution requires a verified Meta Pixel or Dataset signal.',
            );
        }

        $currency = strtoupper(trim((string) $draft->currency));
        $accountCurrency = strtoupper(
            trim((string) $connection->selected_ad_account_currency),
        );

        if ($currency === '' || $accountCurrency === '' || $currency !== $accountCurrency) {
            throw new RuntimeException(
                'Paid Growth budget currency must match the selected Meta ad account currency.',
            );
        }

        $dailyBudgetMajor = is_numeric($draft->daily_budget)
            ? round((float) $draft->daily_budget, 2)
            : null;

        if ($dailyBudgetMajor === null || $dailyBudgetMajor <= 0) {
            throw new RuntimeException(
                'Execution package requires a positive approved daily budget.',
            );
        }

        $dailyBudgetMinor = $this->toMinorUnits(
            $dailyBudgetMajor,
            $currency,
        );

        $geography = is_array($draft->targeting_snapshot['geography'] ?? null)
            ? $draft->targeting_snapshot['geography']
            : [];
        $country = strtoupper(trim((string) ($geography['country'] ?? '')));

        if (preg_match('/^[A-Z]{2}$/', $country) !== 1) {
            throw new RuntimeException(
                'Execution package requires a verified two-letter target country code.',
            );
        }

        $profile = BusinessProfile::query()
            ->where('tenant_id', $tenant->id)
            ->first();

        $website = trim((string) $profile?->website);
        $websiteReady = ! in_array($destination, ['website', 'landing_page'], true)
            || $this->validHttpsUrl($website);

        if (! $websiteReady) {
            throw new RuntimeException(
                'Website paid execution requires a valid HTTPS business website URL.',
            );
        }

        $copy = $this->generateCopy(
            $tenant,
            $draft,
            $profile,
            $destination,
        );

        $version = (int) PaidGrowthExecutionPackage::query()
            ->where('tenant_id', $tenant->id)
            ->where('paid_growth_ad_draft_id', $draft->id)
            ->max('version') + 1;

        $objective = $this->campaignObjective(
            $draft->objective_intent,
            $destination,
        );
        $optimization = $this->optimizationGoal(
            $draft->objective_intent,
            $destination,
            $needsPixel,
        );
        $destinationType = $destination === 'instagram_dm'
            ? 'INSTAGRAM_DIRECT'
            : 'WEBSITE';

        $baseName = Str::limit(
            trim((string) ($draft->product_name
                ?? $draft->commercial_snapshot['product_name']
                ?? 'Paid Growth')),
            70,
            '',
        );
        $suffix = ' | '.$draft->uuid.' | v'.max(1, $version);

        $campaignPayload = [
            'name' => 'AI SMM | '.$baseName.$suffix,
            'objective' => $objective,
            'buying_type' => 'AUCTION',
            'special_ad_categories' => [],
            'status' => 'PAUSED',
        ];

        $targeting = [
            'geo_locations' => [
                'countries' => [$country],
            ],
        ];

        if ($destination === 'instagram_dm') {
            $targeting['publisher_platforms'] = ['instagram'];
        }

        $adsetPayload = [
            'name' => 'AI SMM | '.$baseName.' | Audience'.$suffix,
            'campaign_id' => '{{campaign_id}}',
            'daily_budget' => $dailyBudgetMinor,
            'billing_event' => 'IMPRESSIONS',
            'bid_strategy' => 'LOWEST_COST_WITHOUT_CAP',
            'optimization_goal' => $optimization,
            'destination_type' => $destinationType,
            'targeting' => $targeting,
            'status' => 'PAUSED',
        ];

        if ($needsPixel) {
            $adsetPayload['promoted_object'] = [
                'pixel_id' => $connection->selected_pixel_id,
                'custom_event_type' => 'PURCHASE',
            ];
        }

        $creativeObjectStory = [
            'page_id' => $connection->selected_page_id,
        ];

        if (filled($connection->selected_instagram_actor_id)) {
            // instagram_user_id is the current creative identity field.
            $creativeObjectStory['instagram_user_id']
                = $connection->selected_instagram_actor_id;
        }

        $creativeObjectStory['link_data'] = [
            'message' => $copy['primary_text'],
            'name' => $copy['headline'],
            'description' => $copy['description'],
            'image_hash' => '{{image_hash}}',
            'link' => $destination === 'instagram_dm'
                ? (
                    filled($connection->selected_instagram_username)
                        ? 'https://www.instagram.com/'
                            .rawurlencode($connection->selected_instagram_username)
                            .'/'
                        : 'https://www.instagram.com/'
                )
                : $website,
            'call_to_action' => [
                'type' => $copy['cta'],
            ],
        ];

        $creativePayload = [
            'name' => 'AI SMM | '.$baseName.' | Creative'.$suffix,
            'object_story_spec' => $creativeObjectStory,
        ];

        $adPayload = [
            'name' => 'AI SMM | '.$baseName.' | Ad'.$suffix,
            'adset_id' => '{{adset_id}}',
            'creative' => [
                'creative_id' => '{{creative_id}}',
            ],
            'status' => 'PAUSED',
        ];

        $sourceAssetIds = collect(
            $draft->creative_snapshot['source_asset_ids'] ?? [],
        )
            ->filter(static fn ($id): bool => is_numeric($id))
            ->map(static fn ($id): int => (int) $id)
            ->filter(static fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();

        if ($sourceAssetIds === []) {
            throw new RuntimeException(
                'Execution package requires at least one verified real tenant media asset.',
            );
        }

        $readiness = [
            'strategy_draft_approved' => true,
            'meta_connection_ready' => true,
            'ad_account_ready' => true,
            'page_actor_ready' => true,
            'instagram_actor_ready' => ! $needsInstagram
                || filled($connection->selected_instagram_actor_id),
            'pixel_ready' => ! $needsPixel
                || filled($connection->selected_pixel_id),
            'budget_currency_matches' => true,
            'budget_minor_units_resolved' => true,
            'country_targeting_ready' => true,
            'copy_generated' => true,
            'real_media_snapshot_ready' => true,
            'media_upload_to_meta_pending' => true,
            'meta_validate_only_pending' => true,
            'execution_package_approved' => false,
            'paused_object_creation_ready' => false,
            'activation_allowed' => false,
            'real_money_execution_allowed' => false,
        ];

        return PaidGrowthExecutionPackage::query()->create([
            'tenant_id' => $tenant->id,
            'paid_growth_ad_draft_id' => $draft->id,
            'created_by_user_id' => $createdBy?->id,
            'status' => 'draft',
            'version' => max(1, $version),
            'graph_version' => trim(
                (string) config('social.meta_ads.graph_version', 'v24.0'),
            ),
            'ad_account_id' => $connection->selected_ad_account_id,
            'page_id' => $connection->selected_page_id,
            'instagram_actor_id' => $connection->selected_instagram_actor_id,
            'pixel_id' => $needsPixel
                ? $connection->selected_pixel_id
                : null,
            'currency' => $currency,
            'daily_budget_major' => $dailyBudgetMajor,
            'daily_budget_minor' => $dailyBudgetMinor,
            'copy_snapshot' => [
                ...$copy,
                'source' => 'ai_from_approved_immutable_snapshot',
                'copy_requires_human_approval' => true,
            ],
            'campaign_payload' => $campaignPayload,
            'adset_payload' => $adsetPayload,
            'creative_payload' => $creativePayload,
            'ad_payload' => $adPayload,
            'readiness' => $readiness,
            'safety_constraints' => [
                'payloads_are_preview_only' => true,
                'all_remote_objects_must_start_paused' => true,
                'activation_is_separate_action' => true,
                'execution_package_requires_human_approval' => true,
                'strategy_approval_does_not_imply_execution_approval' => true,
                'budget_guardrail_immutable_from_approved_draft' => true,
                'verified_real_media_required' => true,
                'sensitive_targeting_forbidden' => true,
                'named_person_targeting_forbidden' => true,
                'cross_tenant_private_data_forbidden' => true,
                'meta_write_allowed' => false,
                'activation_allowed' => false,
                'real_money_execution_allowed' => false,
            ],
            'expires_at' => now()->addDays(7),
        ])->load([
            'draft',
            'createdBy:id,name',
            'approvedBy:id,name',
            'rejectedBy:id,name',
        ]);
    }

    private function generateCopy(
        Tenant $tenant,
        PaidGrowthAdDraft $draft,
        ?BusinessProfile $profile,
        string $destination,
    ): array {
        $decoded = $this->openai->generate(
            'paid_growth_execution_copy',
            $this->copySchema(),
            <<<'PROMPT'
You write paid-social ad copy from an already-approved immutable commercial snapshot.

Hard rules:
- Use only facts explicitly present in the supplied approved snapshot and business profile.
- Never invent price, discount, stock, deadline, guarantee, delivery speed, testimonial, award, scarcity, urgency, product property, location, or service condition.
- Never imply knowledge of sensitive personal traits.
- Never target or address the reader by a sensitive trait.
- Never mention competitor names.
- Keep the wording commercial and conversion-oriented, but factual.
- The product/service name must remain faithful to the verified snapshot.
- If destination is Instagram DM, CTA must be SEND_MESSAGE.
- If destination is website/landing page and the commercial goal is a direct order, CTA should normally be SHOP_NOW; otherwise LEARN_MORE.
- Return one final copy set only.
PROMPT,
            [
                'business' => [
                    'name' => $profile?->business_name,
                    'industry' => $profile?->industry,
                    'description' => $profile?->description,
                    'brand_tone' => $profile?->brand_tone,
                    'ai_instructions' => $profile?->ai_instructions,
                    'website' => $profile?->website,
                ],
                'approved_commercial_snapshot' => $draft->commercial_snapshot,
                'approved_targeting_snapshot' => $draft->targeting_snapshot,
                'approved_creative_snapshot' => $draft->creative_snapshot,
                'destination' => $destination,
                'tenant_id' => $tenant->id,
            ],
            (string) config(
                'social.openai.paid_growth.model',
                config('social.openai.director.model', 'gpt-5.6'),
            ),
            'high',
            1800,
        );

        $primary = trim((string) ($decoded['primary_text'] ?? ''));
        $headline = trim((string) ($decoded['headline'] ?? ''));
        $description = trim((string) ($decoded['description'] ?? ''));
        $cta = strtoupper(trim((string) ($decoded['cta'] ?? '')));

        if ($primary === '' || $headline === '') {
            throw new RuntimeException(
                'Paid Growth copy builder returned incomplete ad copy.',
            );
        }

        $allowedCtas = $destination === 'instagram_dm'
            ? ['SEND_MESSAGE']
            : ['SHOP_NOW', 'LEARN_MORE'];

        if (! in_array($cta, $allowedCtas, true)) {
            $cta = $destination === 'instagram_dm'
                ? 'SEND_MESSAGE'
                : 'LEARN_MORE';
        }

        return [
            'primary_text' => Str::limit($primary, 700, ''),
            'headline' => Str::limit($headline, 160, ''),
            'description' => Str::limit($description, 240, ''),
            'cta' => $cta,
            'proof_points' => collect($decoded['proof_points'] ?? [])
                ->filter(static fn ($value): bool => is_string($value))
                ->map(static fn (string $value): string =>
                    Str::limit(trim($value), 240, '')
                )
                ->filter()
                ->take(8)
                ->values()
                ->all(),
            'claims_guardrail_notes' => collect(
                $decoded['claims_guardrail_notes'] ?? [],
            )
                ->filter(static fn ($value): bool => is_string($value))
                ->map(static fn (string $value): string =>
                    Str::limit(trim($value), 240, '')
                )
                ->filter()
                ->take(8)
                ->values()
                ->all(),
        ];
    }

    private function campaignObjective(
        string $objectiveIntent,
        string $destination,
    ): string {
        if ($destination === 'instagram_dm' || $objectiveIntent === 'messages') {
            return 'OUTCOME_ENGAGEMENT';
        }

        if ($objectiveIntent === 'sales') {
            return 'OUTCOME_SALES';
        }

        return 'OUTCOME_TRAFFIC';
    }

    private function optimizationGoal(
        string $objectiveIntent,
        string $destination,
        bool $hasPixel,
    ): string {
        if ($destination === 'instagram_dm' || $objectiveIntent === 'messages') {
            return 'CONVERSATIONS';
        }

        if ($objectiveIntent === 'sales' && $hasPixel) {
            return 'OFFSITE_CONVERSIONS';
        }

        return 'LANDING_PAGE_VIEWS';
    }

    private function toMinorUnits(float $amount, string $currency): int
    {
        $exponent = $this->currencyMinorExponent($currency);
        $multiplier = 10 ** $exponent;
        $minor = (int) round($amount * $multiplier);

        if ($minor <= 0) {
            throw new RuntimeException(
                'Approved paid budget converts to a non-positive Meta budget.',
            );
        }

        return $minor;
    }

    private function currencyMinorExponent(string $currency): int
    {
        $currency = strtoupper($currency);

        $zero = [
            'BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF',
            'KRW', 'PYG', 'RWF', 'UGX', 'UYI', 'VND', 'VUV',
            'XAF', 'XOF', 'XPF',
        ];

        if (in_array($currency, $zero, true)) {
            return 0;
        }

        $three = ['BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND'];

        if (in_array($currency, $three, true)) {
            return 3;
        }

        $four = ['CLF', 'UYW'];

        if (in_array($currency, $four, true)) {
            return 4;
        }

        return 2;
    }

    private function validHttpsUrl(string $url): bool
    {
        if ($url === '' || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        return strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https';
    }

    /** @return array<string,mixed> */
    private function copySchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => [
                'primary_text',
                'headline',
                'description',
                'cta',
                'proof_points',
                'claims_guardrail_notes',
            ],
            'properties' => [
                'primary_text' => ['type' => 'string'],
                'headline' => ['type' => 'string'],
                'description' => ['type' => 'string'],
                'cta' => [
                    'type' => 'string',
                    'enum' => ['SEND_MESSAGE', 'SHOP_NOW', 'LEARN_MORE'],
                ],
                'proof_points' => [
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                    'maxItems' => 8,
                ],
                'claims_guardrail_notes' => [
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                    'maxItems' => 8,
                ],
            ],
        ];
    }
}
