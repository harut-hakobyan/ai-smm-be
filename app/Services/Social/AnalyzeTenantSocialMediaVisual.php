<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialMediaItem;
use App\Models\SocialMediaVisualProfile;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

final class AnalyzeTenantSocialMediaVisual
{
    /** @return array<string,mixed> */
    public function analyze(SocialMediaItem $media, bool $force = false): array
    {
        $url = $this->imageUrl($media);

        if ($url === null) {
            return ['status' => 'unsupported', 'media_id' => $media->id];
        }

        if (! $this->allowedRemoteUrl($url)) {
            return ['status' => 'unsafe_url', 'media_id' => $media->id];
        }

        $download = Http::accept('image/*')
            ->connectTimeout(10)
            ->timeout(30)
            ->retry(2, 500, throw: false)
            ->get($url);

        if (! $download->successful()) {
            return [
                'status' => 'download_failed',
                'media_id' => $media->id,
                'http_status' => $download->status(),
            ];
        }

        $bytes = $download->body();
        if ($bytes === '' || strlen($bytes) > 15 * 1024 * 1024) {
            return ['status' => 'invalid', 'media_id' => $media->id];
        }

        $imageInfo = @getimagesizefromstring($bytes);
        if (! is_array($imageInfo) || ! is_string($imageInfo['mime'] ?? null)) {
            return ['status' => 'invalid_image', 'media_id' => $media->id];
        }

        $mime = (string) $imageInfo['mime'];
        if (! in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            return ['status' => 'unsupported_mime', 'media_id' => $media->id];
        }

        $sourceHash = hash('sha256', $bytes);
        $existing = SocialMediaVisualProfile::query()
            ->where('tenant_id', $media->tenant_id)
            ->where('social_media_item_id', $media->id)
            ->first();

        if (! $force
            && $existing !== null
            && hash_equals((string) $existing->source_hash, $sourceHash)) {
            return [
                'status' => 'cached',
                'media_id' => $media->id,
                'profile' => $this->row($existing),
            ];
        }

        $key = config('social.openai.api_key');
        if (! is_string($key) || trim($key) === '') {
            throw new RuntimeException('OpenAI API key is not configured for visual intelligence.');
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
                'max_output_tokens' => 1800,
                'instructions' => $this->instructions(),
                'input' => [[
                    'role' => 'user',
                    'content' => [
                        [
                            'type' => 'input_text',
                            'text' => 'Classify this Instagram source image or video cover using the fixed visual taxonomy.',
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
                        'name' => 'tenant_social_visual_profile',
                        'strict' => true,
                        'schema' => $this->schema(),
                    ],
                ],
            ]);

        if (! $response->successful() || $response->json('status') !== 'completed') {
            throw new RuntimeException(
                $this->apiFailure('Visual intelligence analysis failed', $response),
            );
        }

        $decoded = json_decode(
            $this->outputText($response),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        $tags = collect(is_array($decoded['tags'] ?? null) ? $decoded['tags'] : [])
            ->filter(static fn ($tag): bool => is_string($tag) && trim($tag) !== '')
            ->map(static fn (string $tag): string => Str::limit(trim($tag), 60, ''))
            ->unique()
            ->take(8)
            ->values()
            ->all();

        $profile = SocialMediaVisualProfile::query()->updateOrCreate(
            [
                'tenant_id' => $media->tenant_id,
                'social_media_item_id' => $media->id,
            ],
            [
                'scene_type' => (string) $decoded['scene_type'],
                'composition' => (string) $decoded['composition'],
                'human_presence' => (string) $decoded['human_presence'],
                'lighting' => (string) $decoded['lighting'],
                'color_profile' => (string) $decoded['color_profile'],
                'visual_energy' => (string) $decoded['visual_energy'],
                'authenticity' => (string) $decoded['authenticity'],
                'text_overlay' => (string) $decoded['text_overlay'],
                'summary' => Str::limit(trim((string) $decoded['summary']), 600, ''),
                'tags' => $tags,
                'confidence' => (string) $decoded['confidence'],
                'model' => Str::limit($model, 100, ''),
                'source_hash' => $sourceHash,
                'analyzed_at' => now(),
            ],
        );

        return [
            'status' => $existing === null ? 'created' : 'updated',
            'media_id' => $media->id,
            'profile' => $this->row($profile),
        ];
    }

    private function imageUrl(SocialMediaItem $media): ?string
    {
        $product = strtoupper((string) $media->media_product_type);
        $type = strtoupper((string) $media->media_type);

        $candidate = ($product === 'REELS' || $type === 'VIDEO')
            ? $media->thumbnail_url
            : ($media->media_url ?: $media->thumbnail_url);

        return is_string($candidate) && trim($candidate) !== ''
            ? trim($candidate)
            : null;
    }

    private function allowedRemoteUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ($parts['scheme'] ?? null) !== 'https') {
            return false;
        }

        $host = mb_strtolower((string) ($parts['host'] ?? ''));
        if ($host === '') {
            return false;
        }

        foreach (['instagram.com', 'cdninstagram.com', 'fbcdn.net'] as $suffix) {
            if ($host === $suffix || str_ends_with($host, '.'.$suffix)) {
                return true;
            }
        }

        return false;
    }

    private function instructions(): string
    {
        return <<<'PROMPT'
Analyze only visible creative characteristics of this business Instagram image or video cover.

The result is descriptive evidence for future organic-content planning. It is NOT a prediction of performance.

Rules:
- Do not identify people.
- Do not infer age, gender, ethnicity, nationality, religion, health, income, politics, sexuality, identity, or other sensitive traits.
- Do not infer exact geography from scenery.
- Do not invent landmarks, products, services, brands, awards, affiliations, events, or hidden context.
- Describe composition and presentation only.
- text_overlay describes visible text density; do not transcribe personal information.
- authenticity describes visual presentation style, not whether a business claim is true.
- Return only the requested structured schema.
PROMPT;
    }

    /** @return array<string,mixed> */
    private function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'scene_type' => [
                    'type' => 'string',
                    'enum' => [
                        'landscape', 'landmark', 'street', 'interior', 'food',
                        'people', 'vehicle', 'product', 'detail', 'mixed', 'other',
                    ],
                ],
                'composition' => [
                    'type' => 'string',
                    'enum' => [
                        'wide', 'medium', 'close_up', 'aerial', 'portrait',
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
                'summary' => ['type' => 'string'],
                'tags' => [
                    'type' => 'array',
                    'minItems' => 3,
                    'maxItems' => 8,
                    'items' => ['type' => 'string'],
                ],
                'confidence' => [
                    'type' => 'string',
                    'enum' => ['low', 'medium', 'high'],
                ],
            ],
            'required' => [
                'scene_type', 'composition', 'human_presence', 'lighting',
                'color_profile', 'visual_energy', 'authenticity', 'text_overlay',
                'summary', 'tags', 'confidence',
            ],
            'additionalProperties' => false,
        ];
    }

    /** @return array<string,mixed> */
    private function row(SocialMediaVisualProfile $profile): array
    {
        return [
            'scene_type' => $profile->scene_type,
            'composition' => $profile->composition,
            'human_presence' => $profile->human_presence,
            'lighting' => $profile->lighting,
            'color_profile' => $profile->color_profile,
            'visual_energy' => $profile->visual_energy,
            'authenticity' => $profile->authenticity,
            'text_overlay' => $profile->text_overlay,
            'summary' => $profile->summary,
            'tags' => $profile->tags ?? [],
            'confidence' => $profile->confidence,
            'analyzed_at' => $profile->analyzed_at?->toIso8601String(),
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

        throw new RuntimeException('Visual intelligence analysis returned no output.');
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
