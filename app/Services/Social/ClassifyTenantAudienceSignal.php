<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialAudienceSignal;
use App\Models\SocialMediaItem;
use App\Models\Tenant;
use App\Services\OpenAI\OpenAiStructuredResponsesClient;
use RuntimeException;

final class ClassifyTenantAudienceSignal
{
    public function __construct(
        private readonly OpenAiStructuredResponsesClient $openai,
        private readonly RecordTenantAgentDecision $decisions,
    ) {}

    public function classify(Tenant $tenant, SocialMediaItem $media): SocialAudienceSignal
    {
        if ((int) $media->tenant_id !== (int) $tenant->id) {
            throw new RuntimeException('Media item does not belong to this tenant.');
        }

        $existing = SocialAudienceSignal::query()
            ->where('tenant_id', $tenant->id)
            ->where('social_media_item_id', $media->id)
            ->first();

        if ($existing) {
            return $existing;
        }

        $caption = trim((string) $media->caption);
        if ($caption === '') {
            throw new RuntimeException('Media item has no caption to classify.');
        }

        $profile = $tenant->businessProfile()->first();

        $result = $this->openai->generate(
            'tenant_audience_content_signal',
            $this->schema(),
            $this->instructions(),
            [
                'business' => [
                    'name' => $profile?->business_name,
                    'industry' => $profile?->industry,
                    'description' => $profile?->description,
                    'languages' => $profile?->languages ?? [],
                    'goals' => $profile?->goals ?? [],
                ],
                'instagram_content' => [
                    'caption' => mb_substr($caption, 0, 2400),
                    'content_type' => $this->contentType($media),
                    'published_at' => $media->published_at?->toIso8601String(),
                ],
            ],
            (string) config('social.openai.creator.model', 'gpt-5.6'),
            'low',
            1800,
        );

        $signal = SocialAudienceSignal::query()->create([
            'tenant_id' => $tenant->id,
            'social_media_item_id' => $media->id,
            'locale' => mb_substr(trim((string) ($result['locale'] ?? 'other')), 0, 16) ?: 'other',
            'content_type' => $this->contentType($media),
            'primary_intent' => $this->enum(
                $result['primary_intent'] ?? null,
                ['inspiration', 'planning', 'price_value', 'trust', 'logistics', 'education', 'engagement', 'support', 'other'],
                'other',
            ),
            'funnel_stage' => $this->enum(
                $result['funnel_stage'] ?? null,
                ['discovery', 'consideration', 'intent', 'trust', 'retention'],
                'discovery',
            ),
            'content_pillar' => $this->nullable($result['content_pillar'] ?? null, 191),
            'hook_family' => $this->enum(
                $result['hook_family'] ?? null,
                ['question', 'list', 'how_to', 'story', 'benefit', 'contrast', 'proof', 'aspiration', 'statement', 'other'],
                'other',
            ),
            'topic' => $this->nullable($result['topic'] ?? null, 191),
            'motivation' => $this->enum(
                $result['motivation'] ?? null,
                ['inspiration', 'convenience', 'value', 'confidence', 'knowledge', 'entertainment', 'support', 'other'],
                'other',
            ),
            'audience_tags' => $this->strings($result['audience_tags'] ?? [], 8, 80),
            'rationale' => $this->nullable($result['rationale'] ?? null, 1200),
            'classification_source' => 'ai',
            'analyzed_at' => now(),
        ]);

        $this->decisions->record(
            $tenant,
            'audience_signal',
            'classified',
            'medium',
            $signal->rationale,
            [
                'media_item_id' => $media->id,
                'primary_intent' => $signal->primary_intent,
                'funnel_stage' => $signal->funnel_stage,
                'content_pillar' => $signal->content_pillar,
                'hook_family' => $signal->hook_family,
                'motivation' => $signal->motivation,
            ],
            [
                'scope' => 'Content-level intent only. No individual demographic or identity inference.',
            ],
        );

        return $signal;
    }

    /** @return array<string,mixed> */
    private function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'locale' => ['type' => 'string'],
                'primary_intent' => [
                    'type' => 'string',
                    'enum' => ['inspiration', 'planning', 'price_value', 'trust', 'logistics', 'education', 'engagement', 'support', 'other'],
                ],
                'funnel_stage' => [
                    'type' => 'string',
                    'enum' => ['discovery', 'consideration', 'intent', 'trust', 'retention'],
                ],
                'content_pillar' => ['type' => ['string', 'null']],
                'hook_family' => [
                    'type' => 'string',
                    'enum' => ['question', 'list', 'how_to', 'story', 'benefit', 'contrast', 'proof', 'aspiration', 'statement', 'other'],
                ],
                'topic' => ['type' => ['string', 'null']],
                'motivation' => [
                    'type' => 'string',
                    'enum' => ['inspiration', 'convenience', 'value', 'confidence', 'knowledge', 'entertainment', 'support', 'other'],
                ],
                'audience_tags' => [
                    'type' => 'array',
                    'maxItems' => 8,
                    'items' => ['type' => 'string'],
                ],
                'rationale' => ['type' => 'string'],
            ],
            'required' => [
                'locale',
                'primary_intent',
                'funnel_stage',
                'content_pillar',
                'hook_family',
                'topic',
                'motivation',
                'audience_tags',
                'rationale',
            ],
            'additionalProperties' => false,
        ];
    }

    private function instructions(): string
    {
        return <<<'PROMPT'
Classify one historical Instagram post for a professional multi-tenant SMM learning system.

Classify the CONTENT and its intended communication role, never the person viewing it. Do not infer demographics, identity, nationality, ethnicity, religion, health, politics, income, age, gender, sexual orientation, or precise location.

Use short canonical English labels for content_pillar, topic and audience_tags even when the caption is in another language. This makes cross-language learning possible.

primary_intent is the practical communication intent of the post.
funnel_stage is the stage the content itself addresses.
hook_family describes the opening/copy mechanism.
motivation describes the content-level motivation being appealed to.

Do not claim that engagement proves a demographic preference. Return only the requested structured classification.
PROMPT;
    }

    private function contentType(SocialMediaItem $media): string
    {
        if (strtoupper((string) $media->media_product_type) === 'REELS') return 'reel';
        if (strtoupper((string) $media->media_type) === 'CAROUSEL_ALBUM') return 'carousel';

        return 'photo';
    }

    /** @param list<string> $allowed */
    private function enum(mixed $value, array $allowed, string $fallback): string
    {
        return is_string($value) && in_array($value, $allowed, true) ? $value : $fallback;
    }

    private function nullable(mixed $value, int $limit): ?string
    {
        return is_string($value) && trim($value) !== ''
            ? mb_substr(trim($value), 0, $limit)
            : null;
    }

    /** @return list<string> */
    private function strings(mixed $value, int $limit, int $length): array
    {
        if (! is_array($value)) return [];

        return collect($value)
            ->filter(static fn ($item): bool => is_string($item) && trim($item) !== '')
            ->map(static fn (string $item): string => mb_substr(trim($item), 0, $length))
            ->unique()
            ->take($limit)
            ->values()
            ->all();
    }
}
