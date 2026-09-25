<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialMediaItem;
use App\Models\SocialVideoProfile;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;

final class AnalyzeTenantSocialVideo
{
    /** @return array<string,mixed> */
    public function analyze(SocialMediaItem $media, bool $force = false): array
    {
        if (! $this->isVideo($media)) {
            return ['status' => 'unsupported', 'media_id' => $media->id];
        }

        $url = is_string($media->media_url) ? trim($media->media_url) : '';
        if ($url === '' || ! $this->allowedRemoteUrl($url)) {
            return ['status' => 'unsafe_or_missing_url', 'media_id' => $media->id];
        }

        $sourcePath = tempnam(sys_get_temp_dir(), 'smm-video-src-');
        if ($sourcePath === false) {
            throw new RuntimeException('Unable to create temporary video source.');
        }

        $framePaths = [];

        try {
            $response = Http::withOptions(['sink' => $sourcePath])
                ->connectTimeout(10)
                ->timeout(60)
                ->retry(2, 500, throw: false)
                ->get($url);

            if (! $response->successful() || ! is_file($sourcePath)) {
                return [
                    'status' => 'download_failed',
                    'media_id' => $media->id,
                    'http_status' => $response->status(),
                ];
            }

            $size = filesize($sourcePath);
            if (! is_int($size) || $size < 1024 || $size > 120 * 1024 * 1024) {
                return ['status' => 'invalid_size', 'media_id' => $media->id];
            }

            $sourceHash = hash_file('sha256', $sourcePath);
            if (! is_string($sourceHash) || $sourceHash === '') {
                throw new RuntimeException('Unable to hash Reel source.');
            }

            $existing = SocialVideoProfile::query()
                ->where('tenant_id', $media->tenant_id)
                ->where('social_media_item_id', $media->id)
                ->first();

            if (! $force
                && $existing
                && hash_equals((string) $existing->source_hash, $sourceHash)) {
                return [
                    'status' => 'cached',
                    'media_id' => $media->id,
                    'profile' => $this->row($existing),
                ];
            }

            $probe = $this->probe($sourcePath);
            $duration = max(1.0, (float) ($probe['duration_seconds'] ?? 1.0));

            foreach ([0.05, 0.50, 0.90] as $index => $ratio) {
                $path = sys_get_temp_dir().'/smm-video-frame-'.Str::uuid().'.jpg';
                if ($this->frame($sourcePath, $path, $duration * $ratio)) {
                    $framePaths[] = $path;
                }
            }

            if ($framePaths === []) {
                throw new RuntimeException('Could not sample frames from Instagram Reel.');
            }

            $key = config('social.openai.api_key');
            if (! is_string($key) || trim($key) === '') {
                throw new RuntimeException('OpenAI API key is not configured for Reel intelligence.');
            }

            $model = (string) config(
                'social.openai.reels.intelligence_model',
                config('social.openai.director.model', 'gpt-5.6'),
            );

            $content = [[
                'type' => 'input_text',
                'text' => 'Analyze these ordered sampled frames (opening, middle, ending when available) from one Instagram Reel.',
            ]];

            foreach ($framePaths as $framePath) {
                $bytes = file_get_contents($framePath);
                if (! is_string($bytes) || $bytes === '') {
                    continue;
                }

                $content[] = [
                    'type' => 'input_image',
                    'image_url' => 'data:image/jpeg;base64,'.base64_encode($bytes),
                ];
            }

            $vision = Http::withToken($key)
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
                        'content' => $content,
                    ]],
                    'text' => [
                        'format' => [
                            'type' => 'json_schema',
                            'name' => 'tenant_reel_video_profile',
                            'strict' => true,
                            'schema' => $this->schema(),
                        ],
                    ],
                ]);

            if (! $vision->successful() || $vision->json('status') !== 'completed') {
                throw new RuntimeException(
                    $this->apiFailure('Reel video intelligence failed', $vision),
                );
            }

            $decoded = json_decode(
                $this->outputText($vision),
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

            $profile = SocialVideoProfile::query()->updateOrCreate(
                [
                    'tenant_id' => $media->tenant_id,
                    'social_media_item_id' => $media->id,
                ],
                [
                    'duration_ms' => (int) round($duration * 1000),
                    'orientation' => $probe['orientation'],
                    'has_audio' => $probe['has_audio'],
                    'opening_scene_type' => (string) $decoded['opening_scene_type'],
                    'dominant_scene_type' => (string) $decoded['dominant_scene_type'],
                    'human_presence' => (string) $decoded['human_presence'],
                    'lighting' => (string) $decoded['lighting'],
                    'visual_energy' => (string) $decoded['visual_energy'],
                    'scene_variety' => (string) $decoded['scene_variety'],
                    'authenticity' => (string) $decoded['authenticity'],
                    'summary' => Str::limit(trim((string) $decoded['summary']), 700, ''),
                    'tags' => $tags,
                    'confidence' => (string) $decoded['confidence'],
                    'model' => Str::limit($model, 100, ''),
                    'source_hash' => $sourceHash,
                    'analyzed_at' => now(),
                ],
            );

            return [
                'status' => $existing ? 'updated' : 'created',
                'media_id' => $media->id,
                'profile' => $this->row($profile),
            ];
        } finally {
            @unlink($sourcePath);
            foreach ($framePaths as $path) {
                @unlink($path);
            }
        }
    }

    private function isVideo(SocialMediaItem $media): bool
    {
        return strtoupper((string) $media->media_type) === 'VIDEO'
            || strtoupper((string) $media->media_product_type) === 'REELS';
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

    /** @return array{duration_seconds:float,orientation:string,has_audio:bool} */
    private function probe(string $path): array
    {
        $process = new Process([
            'ffprobe',
            '-v', 'error',
            '-show_entries', 'format=duration',
            '-show_entries', 'stream=codec_type,width,height',
            '-of', 'json',
            $path,
        ]);
        $process->setTimeout(25);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException('ffprobe could not inspect Instagram Reel.');
        }

        $decoded = json_decode($process->getOutput(), true);
        if (! is_array($decoded)) {
            throw new RuntimeException('ffprobe returned invalid Reel metadata.');
        }

        $duration = (float) ($decoded['format']['duration'] ?? 0);
        $width = 0;
        $height = 0;
        $hasAudio = false;

        foreach (is_array($decoded['streams'] ?? null) ? $decoded['streams'] : [] as $stream) {
            if (($stream['codec_type'] ?? null) === 'video' && $width === 0) {
                $width = (int) ($stream['width'] ?? 0);
                $height = (int) ($stream['height'] ?? 0);
            }

            if (($stream['codec_type'] ?? null) === 'audio') {
                $hasAudio = true;
            }
        }

        $orientation = match (true) {
            $width > 0 && $height > $width => 'vertical',
            $width > 0 && $width > $height => 'horizontal',
            $width > 0 && $width === $height => 'square',
            default => 'unknown',
        };

        return [
            'duration_seconds' => max(0.0, $duration),
            'orientation' => $orientation,
            'has_audio' => $hasAudio,
        ];
    }

    private function frame(
        string $source,
        string $output,
        float $seconds,
    ): bool {
        $process = new Process([
            'ffmpeg',
            '-hide_banner',
            '-loglevel', 'error',
            '-ss', number_format(max(0, $seconds), 3, '.', ''),
            '-i', $source,
            '-frames:v', '1',
            '-vf', 'scale=768:-2:force_original_aspect_ratio=decrease',
            '-q:v', '3',
            '-y',
            $output,
        ]);
        $process->setTimeout(30);
        $process->run();

        return $process->isSuccessful()
            && is_file($output)
            && filesize($output) > 512;
    }

    private function instructions(): string
    {
        return <<<'PROMPT'
Analyze only visible creative characteristics of the ordered sampled frames from one business Instagram Reel.

This is descriptive evidence for organic-content learning, not identity recognition or performance prediction.

Rules:
- Do not identify people.
- Do not infer age, gender, ethnicity, nationality, religion, health, income, politics, sexuality, identity or other sensitive traits.
- Do not infer exact geography or name landmarks unless supplied elsewhere; no external facts are supplied here.
- opening_scene_type describes the first sampled frame.
- dominant_scene_type describes the overall sampled visual theme.
- scene_variety describes how much the sampled visual content changes across the Reel.
- authenticity describes visual presentation style, not factual truth.
- Describe visible creative traits only.
PROMPT;
    }

    /** @return array<string,mixed> */
    private function schema(): array
    {
        $sceneTypes = [
            'landscape', 'landmark', 'street', 'interior', 'food',
            'people', 'vehicle', 'product', 'detail', 'mixed', 'other',
        ];

        return [
            'type' => 'object',
            'properties' => [
                'opening_scene_type' => [
                    'type' => 'string',
                    'enum' => $sceneTypes,
                ],
                'dominant_scene_type' => [
                    'type' => 'string',
                    'enum' => $sceneTypes,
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
                'visual_energy' => [
                    'type' => 'string',
                    'enum' => ['calm', 'balanced', 'dynamic'],
                ],
                'scene_variety' => [
                    'type' => 'string',
                    'enum' => ['low', 'medium', 'high'],
                ],
                'authenticity' => [
                    'type' => 'string',
                    'enum' => ['candid', 'documentary', 'editorial', 'polished', 'mixed'],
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
                'opening_scene_type',
                'dominant_scene_type',
                'human_presence',
                'lighting',
                'visual_energy',
                'scene_variety',
                'authenticity',
                'summary',
                'tags',
                'confidence',
            ],
            'additionalProperties' => false,
        ];
    }

    /** @return array<string,mixed> */
    private function row(SocialVideoProfile $profile): array
    {
        return [
            'duration_seconds' => $profile->duration_ms !== null
                ? round($profile->duration_ms / 1000, 2)
                : null,
            'orientation' => $profile->orientation,
            'has_audio' => $profile->has_audio,
            'opening_scene_type' => $profile->opening_scene_type,
            'dominant_scene_type' => $profile->dominant_scene_type,
            'human_presence' => $profile->human_presence,
            'lighting' => $profile->lighting,
            'visual_energy' => $profile->visual_energy,
            'scene_variety' => $profile->scene_variety,
            'authenticity' => $profile->authenticity,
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

        throw new RuntimeException('Reel video intelligence returned no output.');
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
