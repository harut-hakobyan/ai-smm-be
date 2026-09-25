<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialSourceAsset;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

final class AnalyzeTenantSourceImage
{
    public const PROFILE_VERSION = 2;
    /** @return array<string,mixed> */
    public function analyze(SocialSourceAsset $asset, bool $force = false): array
    {
        if ($asset->asset_type !== 'image'
            || $asset->status !== 'active'
            || $asset->ai_enabled !== true) {
            return ['status' => 'unsupported', 'asset_id' => $asset->id];
        }

        $metadata = is_array($asset->metadata) ? $asset->metadata : [];
        $existingProfile = is_array($metadata['image_profile'] ?? null)
            ? $metadata['image_profile']
            : null;

        if (! $force
            && is_array($existingProfile)
            && (int) ($existingProfile['profile_version'] ?? 1) >= self::PROFILE_VERSION) {
            return [
                'status' => 'cached',
                'asset_id' => $asset->id,
                'profile' => $existingProfile,
            ];
        }

        $bytes = Storage::disk($asset->disk)->get($asset->path);
        if (! is_string($bytes) || $bytes === '' || strlen($bytes) > 15 * 1024 * 1024) {
            return ['status' => 'invalid_size', 'asset_id' => $asset->id];
        }

        $imageInfo = @getimagesizefromstring($bytes);
        if (! is_array($imageInfo) || ! is_string($imageInfo['mime'] ?? null)) {
            return ['status' => 'invalid_image', 'asset_id' => $asset->id];
        }

        $mime = (string) $imageInfo['mime'];
        if (! in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            return ['status' => 'unsupported_mime', 'asset_id' => $asset->id];
        }

        $key = config('social.openai.api_key');
        if (! is_string($key) || trim($key) === '') {
            throw new RuntimeException('OpenAI API key is not configured for source-image intelligence.');
        }

        $model = (string) config(
            'social.openai.visual.intelligence_model',
            config('social.openai.visual.critic_model', 'gpt-5.6'),
        );

        $response = Http::withToken($key)
            ->acceptJson()
            ->connectTimeout(10)
            ->timeout(90)
            ->post('https://api.openai.com/v1/responses', [
                'model' => $model,
                'store' => false,
                'reasoning' => ['effort' => 'low'],
                'max_output_tokens' => 2800,
                'instructions' => $this->instructions(),
                'input' => [[
                    'role' => 'user',
                    'content' => [
                        [
                            'type' => 'input_text',
                            'text' => 'Analyze this client-owned source image for future organic Instagram content planning.',
                        ],
                        [
                            'type' => 'input_image',
                            'image_url' => 'data:'.$mime.';base64,'.base64_encode($bytes),
                        ],
                    ],
                ]],
                'text' => [
                    'format' => [
                        'type' => 'json_schema',
                        'name' => 'tenant_source_image_profile',
                        'strict' => true,
                        'schema' => $this->schema(),
                    ],
                ],
            ]);

        if (! $response->successful() || $response->json('status') !== 'completed') {
            throw new RuntimeException(
                $this->apiFailure('Source-image analysis failed', $response),
            );
        }

        $decoded = json_decode(
            $this->outputText($response),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        $profile = [
            'profile_version' => self::PROFILE_VERSION,
            'subject_category' => (string) $decoded['subject_category'],
            'composition' => (string) $decoded['composition'],
            'human_presence' => (string) $decoded['human_presence'],
            'lighting' => (string) $decoded['lighting'],
            'color_profile' => (string) $decoded['color_profile'],
            'visual_energy' => (string) $decoded['visual_energy'],
            'authenticity' => (string) $decoded['authenticity'],
            'text_overlay' => (string) $decoded['text_overlay'],
            'seasonality' => (string) $decoded['seasonality'],
            'seasonal_fit' => collect(is_array($decoded['seasonal_fit'] ?? null) ? $decoded['seasonal_fit'] : [])
                ->filter(static fn ($value): bool => is_string($value) && trim($value) !== '')
                ->map(static fn (string $value): string => trim($value))
                ->unique()
                ->take(5)
                ->values()
                ->all(),
            'occasion_fit' => collect(is_array($decoded['occasion_fit'] ?? null) ? $decoded['occasion_fit'] : [])
                ->filter(static fn ($value): bool => is_string($value) && trim($value) !== '')
                ->map(static fn (string $value): string => Str::limit(trim($value), 80, ''))
                ->unique()
                ->take(8)
                ->values()
                ->all(),
            'seasonal_signals' => collect(is_array($decoded['seasonal_signals'] ?? null) ? $decoded['seasonal_signals'] : [])
                ->filter(static fn ($value): bool => is_string($value) && trim($value) !== '')
                ->map(static fn (string $value): string => Str::limit(trim($value), 120, ''))
                ->unique()
                ->take(6)
                ->values()
                ->all(),
            'summary' => Str::limit(trim((string) $decoded['summary']), 700, ''),
            'tags' => collect(is_array($decoded['tags'] ?? null) ? $decoded['tags'] : [])
                ->filter(static fn ($tag): bool => is_string($tag) && trim($tag) !== '')
                ->map(static fn (string $tag): string => Str::limit(trim($tag), 60, ''))
                ->unique()
                ->take(10)
                ->values()
                ->all(),
            'content_opportunities' => collect(
                is_array($decoded['content_opportunities'] ?? null)
                    ? $decoded['content_opportunities']
                    : [],
            )
                ->filter(static fn ($value): bool => is_string($value) && trim($value) !== '')
                ->map(static fn (string $value): string => Str::limit(trim($value), 100, ''))
                ->unique()
                ->take(6)
                ->values()
                ->all(),
            'suggested_formats' => collect(
                is_array($decoded['suggested_formats'] ?? null)
                    ? $decoded['suggested_formats']
                    : [],
            )
                ->filter(static fn ($value): bool =>
                    in_array($value, ['photo', 'carousel', 'story'], true)
                )
                ->unique()
                ->values()
                ->all(),
            'confidence' => (string) $decoded['confidence'],
            'model' => $model,
            'analyzed_at' => now()->toIso8601String(),
        ];

        $metadata['image_profile'] = $profile;
        $asset->forceFill(['metadata' => $metadata])->save();

        return [
            'status' => 'created',
            'asset_id' => $asset->id,
            'profile' => $profile,
        ];
    }

    private function instructions(): string
    {
        return <<<'PROMPT'
Analyze only visible creative characteristics of this client-owned business image.

The result is descriptive media-library metadata used by an AI SMM system to decide whether the image may fit future organic Instagram content.

Rules:
- Do not identify people.
- Do not infer age, gender, ethnicity, nationality, religion, health, income, politics, sexuality, identity, or other sensitive traits.
- Do not infer exact geography, brands, products, services, events, prices, availability, awards, testimonials, or hidden context unless visibly unambiguous.
- Describe visible subject matter, composition, presentation style, colors and likely creative-use directions.
- content_opportunities must be generic creative directions, not invented business claims.
- suggested_formats describes visual suitability only.
- text_overlay describes visible text density; do not transcribe personal information.
- authenticity describes presentation style, not factual truth.
- Analyze seasonal suitability from visible creative signals, not from assumptions about when or where the image was captured.
- seasonality means whether the creative appears broadly year-round, season-specific, mixed, or unclear.
- seasonal_fit means seasons in which the visible creative could naturally fit. Use year_round when no meaningful seasonal restriction is visible.
- occasion_fit may describe plausible marketing occasions suggested by visible creative signals (for example romantic gifting, birthday, graduation, wedding, holiday gifting, travel season), but must never claim the image was actually created for that occasion.
- seasonal_signals must contain only visible cues that support the seasonal/occasion assessment. If there are no reliable cues, return an empty array and use unclear/year_round conservatively.
- Return only the requested structured schema.
PROMPT;
    }

    /** @return array<string,mixed> */
    private function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'subject_category' => [
                    'type' => 'string',
                    'enum' => [
                        'product', 'process', 'detail', 'people', 'food',
                        'interior', 'exterior', 'vehicle', 'landscape',
                        'service_context', 'mixed', 'other',
                    ],
                ],
                'composition' => [
                    'type' => 'string',
                    'enum' => [
                        'wide', 'medium', 'close_up', 'portrait', 'flat_lay',
                        'symmetry', 'leading_lines', 'mixed', 'other',
                    ],
                ],
                'human_presence' => [
                    'type' => 'string',
                    'enum' => ['none', 'incidental', 'prominent'],
                ],
                'lighting' => [
                    'type' => 'string',
                    'enum' => [
                        'golden_hour', 'daylight', 'blue_hour', 'night',
                        'indoor', 'studio', 'mixed', 'unknown',
                    ],
                ],
                'color_profile' => [
                    'type' => 'string',
                    'enum' => ['warm', 'cool', 'neutral', 'vivid', 'muted', 'mixed'],
                ],
                'visual_energy' => [
                    'type' => 'string',
                    'enum' => ['calm', 'balanced', 'dynamic'],
                ],
                'authenticity' => [
                    'type' => 'string',
                    'enum' => ['candid', 'documentary', 'editorial', 'polished', 'mixed'],
                ],
                'text_overlay' => [
                    'type' => 'string',
                    'enum' => ['none', 'light', 'heavy'],
                ],
                'seasonality' => [
                    'type' => 'string',
                    'enum' => ['year_round', 'seasonal', 'mixed', 'unclear'],
                ],
                'seasonal_fit' => [
                    'type' => 'array',
                    'minItems' => 1,
                    'maxItems' => 5,
                    'items' => [
                        'type' => 'string',
                        'enum' => ['spring', 'summer', 'autumn', 'winter', 'year_round'],
                    ],
                ],
                'occasion_fit' => [
                    'type' => 'array',
                    'minItems' => 0,
                    'maxItems' => 8,
                    'items' => ['type' => 'string'],
                ],
                'seasonal_signals' => [
                    'type' => 'array',
                    'minItems' => 0,
                    'maxItems' => 6,
                    'items' => ['type' => 'string'],
                ],
                'summary' => ['type' => 'string'],
                'tags' => [
                    'type' => 'array',
                    'minItems' => 3,
                    'maxItems' => 10,
                    'items' => ['type' => 'string'],
                ],
                'content_opportunities' => [
                    'type' => 'array',
                    'minItems' => 1,
                    'maxItems' => 6,
                    'items' => ['type' => 'string'],
                ],
                'suggested_formats' => [
                    'type' => 'array',
                    'minItems' => 1,
                    'maxItems' => 3,
                    'items' => [
                        'type' => 'string',
                        'enum' => ['photo', 'carousel', 'story'],
                    ],
                ],
                'confidence' => [
                    'type' => 'string',
                    'enum' => ['low', 'medium', 'high'],
                ],
            ],
            'required' => [
                'subject_category', 'composition', 'human_presence', 'lighting',
                'color_profile', 'visual_energy', 'authenticity', 'text_overlay',
                'seasonality', 'seasonal_fit', 'occasion_fit', 'seasonal_signals',
                'summary', 'tags', 'content_opportunities', 'suggested_formats',
                'confidence',
            ],
            'additionalProperties' => false,
        ];
    }

    private function outputText(Response $response): string
    {
        foreach ($response->json('output', []) as $output) {
            if (! is_array($output)) {
                continue;
            }

            foreach ($output['content'] ?? [] as $part) {
                if (($part['type'] ?? null) === 'output_text'
                    && is_string($part['text'] ?? null)) {
                    return $part['text'];
                }
            }
        }

        throw new RuntimeException('Source-image analysis returned no output.');
    }

    private function apiFailure(string $prefix, Response $response): string
    {
        $parts = array_values(array_filter([
            $response->json('status'),
            $response->json('incomplete_details.reason'),
            $response->json('error.code'),
            $response->json('error.type'),
            is_string($response->json('error.message'))
                ? mb_substr((string) $response->json('error.message'), 0, 400)
                : null,
        ], static fn ($value): bool => is_string($value) && $value !== ''));

        return $prefix.' (HTTP '.$response->status()
            .($parts !== [] ? ' / '.implode(' / ', array_unique($parts)) : '')
            .').';
    }
}
