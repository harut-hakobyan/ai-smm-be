<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialSourceAsset;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;

final class AnalyzeTenantSourceVideo
{
    public const PROFILE_VERSION = 2;
    /** @return array<string,mixed> */
    public function analyze(SocialSourceAsset $asset, bool $force = false): array
    {
        if ($asset->asset_type !== 'video'
            || $asset->status !== 'active'
            || $asset->ai_enabled !== true) {
            return ['status' => 'unsupported', 'asset_id' => $asset->id];
        }

        $metadata = is_array($asset->metadata) ? $asset->metadata : [];
        $existingProfile = is_array($metadata['video_profile'] ?? null)
            ? $metadata['video_profile']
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

        $sourcePath = tempnam(sys_get_temp_dir(), 'smm-source-video-');
        if ($sourcePath === false) {
            throw new RuntimeException('Unable to create temporary source-video file.');
        }

        $frames = [];

        try {
            $stream = Storage::disk($asset->disk)->readStream($asset->path);
            if (! is_resource($stream)) {
                throw new RuntimeException('Unable to read tenant source video.');
            }

            $target = fopen($sourcePath, 'wb');
            if (! is_resource($target)) {
                fclose($stream);
                throw new RuntimeException('Unable to create local source-video file.');
            }

            try {
                stream_copy_to_stream($stream, $target);
            } finally {
                fclose($stream);
                fclose($target);
            }

            $size = filesize($sourcePath);
            if (! is_int($size) || $size < 1024 || $size > 150 * 1024 * 1024) {
                return ['status' => 'invalid_size', 'asset_id' => $asset->id];
            }

            $probe = $this->probe($sourcePath);
            $duration = max(1.0, (float) ($probe['duration_seconds'] ?? 1.0));

            foreach ([0.05, 0.50, 0.90] as $ratio) {
                $path = sys_get_temp_dir().'/smm-source-frame-'.Str::uuid().'.jpg';
                if ($this->frame($sourcePath, $path, $duration * $ratio)) {
                    $frames[] = $path;
                }
            }

            if ($frames === []) {
                throw new RuntimeException('Could not sample tenant source video frames.');
            }

            $key = config('social.openai.api_key');
            if (! is_string($key) || trim($key) === '') {
                throw new RuntimeException('OpenAI API key is not configured for Reel source analysis.');
            }

            $model = (string) config(
                'social.openai.reels.intelligence_model',
                config('social.openai.director.model', 'gpt-5.6'),
            );

            $content = [[
                'type' => 'input_text',
                'text' => 'Analyze these ordered sampled frames from one client-owned source video for organic Instagram Reel planning.',
            ]];

            foreach ($frames as $frame) {
                $bytes = file_get_contents($frame);
                if (! is_string($bytes) || $bytes === '') {
                    continue;
                }

                $content[] = [
                    'type' => 'input_image',
                    'image_url' => 'data:image/jpeg;base64,'.base64_encode($bytes),
                ];
            }

            $response = Http::withToken($key)
                ->acceptJson()
                ->connectTimeout(10)
                ->timeout(90)
                ->post('https://api.openai.com/v1/responses', [
                    'model' => $model,
                    'store' => false,
                    'reasoning' => ['effort' => 'low'],
                    'max_output_tokens' => 2500,
                    'instructions' => $this->instructions(),
                    'input' => [[
                        'role' => 'user',
                        'content' => $content,
                    ]],
                    'text' => [
                        'format' => [
                            'type' => 'json_schema',
                            'name' => 'tenant_source_video_profile',
                            'strict' => true,
                            'schema' => $this->schema(),
                        ],
                    ],
                ]);

            if (! $response->successful() || $response->json('status') !== 'completed') {
                throw new RuntimeException(
                    $this->apiFailure('Source-video analysis failed', $response),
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
                'duration_seconds' => round($duration, 2),
                'orientation' => $probe['orientation'],
                'has_audio' => $probe['has_audio'],
                'opening_scene_type' => (string) $decoded['opening_scene_type'],
                'dominant_scene_type' => (string) $decoded['dominant_scene_type'],
                'human_presence' => (string) $decoded['human_presence'],
                'lighting' => (string) $decoded['lighting'],
                'visual_energy' => (string) $decoded['visual_energy'],
                'scene_variety' => (string) $decoded['scene_variety'],
                'authenticity' => (string) $decoded['authenticity'],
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
                    ->take(8)
                    ->values()
                    ->all(),
                'confidence' => (string) $decoded['confidence'],
                'model' => $model,
                'analyzed_at' => now()->toIso8601String(),
            ];

            $metadata['video_profile'] = $profile;

            $asset->forceFill([
                'duration_ms' => (int) round($duration * 1000),
                'orientation' => $probe['orientation'],
                'metadata' => $metadata,
            ])->save();

            return [
                'status' => 'created',
                'asset_id' => $asset->id,
                'profile' => $profile,
            ];
        } finally {
            @unlink($sourcePath);
            foreach ($frames as $frame) {
                @unlink($frame);
            }
        }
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
            throw new RuntimeException('ffprobe could not inspect source video.');
        }

        $decoded = json_decode($process->getOutput(), true);
        if (! is_array($decoded)) {
            throw new RuntimeException('ffprobe returned invalid source-video metadata.');
        }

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

        return [
            'duration_seconds' => max(0.0, (float) ($decoded['format']['duration'] ?? 0)),
            'orientation' => match (true) {
                $width > 0 && $height > $width => 'vertical',
                $width > 0 && $width > $height => 'horizontal',
                $width > 0 && $width === $height => 'square',
                default => 'unknown',
            },
            'has_audio' => $hasAudio,
        ];
    }

    private function frame(string $source, string $output, float $seconds): bool
    {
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
Analyze only visible creative characteristics of sampled frames from one client-owned source video.

This is descriptive media-library metadata for organic Instagram Reel planning.

Rules:
- Do not identify people.
- Do not infer age, gender, ethnicity, nationality, religion, health, income, politics, sexuality, identity or other sensitive traits.
- Do not infer exact geography, products, services, brands, events or landmarks that are not explicitly supplied.
- opening_scene_type describes the opening sample.
- dominant_scene_type describes the overall sampled visual theme.
- scene_variety describes how much the sampled visual content changes.
- authenticity describes presentation style, not factual truth.
- Analyze seasonal suitability from visible creative signals across the sampled frames, not from assumptions about when or where the video was captured.
- seasonality means whether the creative appears broadly year-round, season-specific, mixed, or unclear.
- seasonal_fit means seasons in which the visible creative could naturally fit. Use year_round when no meaningful seasonal restriction is visible.
- occasion_fit may describe plausible marketing occasions suggested by visible creative signals, but must never claim the footage was actually recorded for that occasion.
- seasonal_signals must contain only visible cues supporting that assessment. If cues are weak, use unclear/year_round conservatively.
- Return only visible creative traits.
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
                'opening_scene_type' => ['type' => 'string', 'enum' => $sceneTypes],
                'dominant_scene_type' => ['type' => 'string', 'enum' => $sceneTypes],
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
                'seasonality',
                'seasonal_fit',
                'occasion_fit',
                'seasonal_signals',
                'summary',
                'tags',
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

        throw new RuntimeException('Source-video analysis returned no output.');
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
