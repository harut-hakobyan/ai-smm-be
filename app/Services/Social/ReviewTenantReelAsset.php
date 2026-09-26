<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialVisualAsset;
use App\Models\SocialVisualReview;
use App\Models\Tenant;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;

final class ReviewTenantReelAsset
{
    public function review(Tenant $tenant, SocialVisualAsset $asset): SocialVisualReview
    {
        if ($asset->tenant_id !== $tenant->id
            || $asset->asset_type !== 'video'
            || ! in_array($asset->purpose, ['reel', 'story_video'], true)) {
            throw new RuntimeException(
                'Video asset does not belong to this tenant or is not a supported Reel/Story video.',
            );
        }

        $existing = $asset->review()->first();
        if ($existing) {
            return $existing;
        }

        $asset->loadMissing('draft');
        $draft = $asset->draft;

        if (! $draft) {
            throw new RuntimeException('Short-form video draft context is missing.');
        }

        $source = is_array($draft->source_snapshot)
            ? $draft->source_snapshot
            : [];
        $businessFacts = is_array($source['business_facts'] ?? null)
            ? $source['business_facts']
            : [];
        $metadata = is_array($asset->metadata) ? $asset->metadata : [];
        $blueprint = is_array($metadata['reel_blueprint'] ?? null)
            ? $metadata['reel_blueprint']
            : [];

        $localPath = tempnam(sys_get_temp_dir(), 'smm-reel-review-');

        if ($localPath === false) {
            throw new RuntimeException('Unable to create temporary short-form video review file.');
        }

        $frames = [];

        try {
            $this->copyAssetToLocal($asset, $localPath);

            $duration = $this->duration($localPath);
            foreach ([0.08, 0.50, 0.92] as $ratio) {
                $frame = sys_get_temp_dir().'/smm-reel-qc-'.Str::uuid().'.jpg';

                if ($this->frame($localPath, $frame, $duration * $ratio)) {
                    $frames[] = $frame;
                }
            }

            if ($frames === []) {
                throw new RuntimeException('Short-form Video Critic could not sample rendered frames.');
            }

            $content = [[
                'type' => 'input_text',
                'text' => json_encode([
                    'business_facts' => $businessFacts,
                    'draft' => [
                        'content_type' => $draft->content_type,
                        'language' => $draft->language,
                        'funnel_stage' => $draft->funnel_stage,
                        'content_pillar' => $draft->content_pillar,
                        'angle' => $draft->angle,
                        'hook' => $draft->hook,
                        'headline' => $draft->headline,
                        'cta' => $draft->cta,
                        'visual_brief' => $draft->visual_brief,
                    ],
                    'video_asset' => [
                        'purpose' => $asset->purpose,
                        'duration_seconds' => round($duration, 2),
                        'width' => $asset->width,
                        'height' => $asset->height,
                        'blueprint' => $blueprint,
                        'source_audio_preserved' => $metadata['source_audio_preserved'] ?? null,
                        'text_overlay_burned_in' => $metadata['text_overlay_burned_in'] ?? null,
                    ],
                ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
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

            $response = Http::withToken($this->apiKey())
                ->acceptJson()
                ->connectTimeout(10)
                ->timeout(90)
                ->post('https://api.openai.com/v1/responses', [
                    'model' => (string) config(
                        'social.openai.reels.critic_model',
                        config('social.openai.visual.critic_model', 'gpt-5.6'),
                    ),
                    'store' => false,
                    'reasoning' => ['effort' => 'low'],
                    'max_output_tokens' => 2600,
                    'instructions' => $this->instructions(),
                    'input' => [[
                        'role' => 'user',
                        'content' => $content,
                    ]],
                    'text' => [
                        'format' => [
                            'type' => 'json_schema',
                            'name' => 'tenant_reel_quality_review',
                            'strict' => true,
                            'schema' => $this->schema(),
                        ],
                    ],
                ]);

            if (! $response->successful() || $response->json('status') !== 'completed') {
                throw new RuntimeException(
                    $this->failure('Short-form Video Critic review failed', $response),
                );
            }

            $decoded = json_decode(
                $this->outputText($response),
                true,
                512,
                JSON_THROW_ON_ERROR,
            );

            $score = $this->score($decoded['score'] ?? null);
            $alignment = $this->score($decoded['brief_alignment_score'] ?? null);
            $factual = $this->score($decoded['factual_visual_safety_score'] ?? null);
            $brand = $this->score($decoded['brand_fit_score'] ?? null);
            $platform = $this->score($decoded['platform_fit_score'] ?? null);
            $textSafety = $this->score($decoded['text_safety_score'] ?? null);

            $status = $this->status(
                $score,
                $alignment,
                $factual,
                $brand,
                $platform,
                $textSafety,
            );

            $review = SocialVisualReview::query()->create([
                'tenant_id' => $tenant->id,
                'social_visual_asset_id' => $asset->id,
                'status' => $status,
                'score' => $score,
                'brief_alignment_score' => $alignment,
                'factual_visual_safety_score' => $factual,
                'brand_fit_score' => $brand,
                'platform_fit_score' => $platform,
                'text_safety_score' => $textSafety,
                'rationale' => mb_substr(
                    trim((string) ($decoded['rationale'] ?? 'No rationale returned.')),
                    0,
                    3000,
                ),
                'issues' => $this->strings($decoded['issues'] ?? [], 8, 500),
                'suggestions' => $this->strings($decoded['suggestions'] ?? [], 8, 500),
            ]);

            $asset->forceFill([
                'status' => $status,
                'approved_at' => $status === 'approved' ? now() : null,
            ])->save();

            return $review;
        } finally {
            @unlink($localPath);
            foreach ($frames as $frame) {
                @unlink($frame);
            }
        }
    }

    private function copyAssetToLocal(
        SocialVisualAsset $asset,
        string $path,
    ): void {
        $stream = Storage::disk($asset->disk)->readStream($asset->path);

        if (! is_resource($stream)) {
            throw new RuntimeException('Unable to read rendered short-form video.');
        }

        $target = fopen($path, 'wb');

        if (! is_resource($target)) {
            fclose($stream);
            throw new RuntimeException('Unable to create short-form video review file.');
        }

        try {
            stream_copy_to_stream($stream, $target);
        } finally {
            fclose($stream);
            fclose($target);
        }
    }

    private function duration(string $path): float
    {
        $process = new Process([
            'ffprobe',
            '-v', 'error',
            '-show_entries', 'format=duration',
            '-of', 'default=noprint_wrappers=1:nokey=1',
            $path,
        ]);
        $process->setTimeout(20);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException('ffprobe could not inspect rendered short-form video.');
        }

        return max(1.0, (float) trim($process->getOutput()));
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

    /** @return array<string,mixed> */
    private function schema(): array
    {
        $score = ['type' => 'integer', 'minimum' => 0, 'maximum' => 100];

        return [
            'type' => 'object',
            'properties' => [
                'score' => $score,
                'brief_alignment_score' => $score,
                'factual_visual_safety_score' => $score,
                'brand_fit_score' => $score,
                'platform_fit_score' => $score,
                'text_safety_score' => $score,
                'rationale' => ['type' => 'string'],
                'issues' => [
                    'type' => 'array',
                    'maxItems' => 8,
                    'items' => ['type' => 'string'],
                ],
                'suggestions' => [
                    'type' => 'array',
                    'maxItems' => 8,
                    'items' => ['type' => 'string'],
                ],
            ],
            'required' => [
                'score',
                'brief_alignment_score',
                'factual_visual_safety_score',
                'brand_fit_score',
                'platform_fit_score',
                'text_safety_score',
                'rationale',
                'issues',
                'suggestions',
            ],
            'additionalProperties' => false,
        ];
    }

    private function instructions(): string
    {
        return <<<'PROMPT'
Act as a conservative Instagram short-form Video Critic.

You receive business facts, the intended Reel or video Story draft/blueprint, and ordered sampled frames from the rendered opening, middle and ending.

Judge only visible and supplied evidence.

Score 0-100:
- score: overall usefulness and production quality.
- brief_alignment_score: fit with the requested content strategy, angle, hook and visual brief.
- factual_visual_safety_score: penalize unsupported specific products, places, landmarks, services, awards, affiliations, events, testimonials or other concrete business claims.
- brand_fit_score: appropriateness for the stated business, industry and tone.
- platform_fit_score: vertical composition, legibility, safe-space, visual pacing and suitability for the requested Instagram Reel or Story based on the sampled frames and blueprint. For story_video, keep important content away from extreme top/bottom Story UI zones and favor a concise self-contained moment.
- text_safety_score: correctness and legibility of visible overlay text; strongly penalize gibberish, malformed text, unintended logos/watermarks or fabricated branding.

Important:
- The sampled frames do not reveal every moment of the video. Do not invent unseen problems.
- Do not identify people or infer sensitive traits.
- Do not infer exact geography from scenery.
- A controlled edit can reuse one source video; do not penalize that by itself.
- Be strict about broken crops, black bars that dominate the frame, malformed overlay text, obvious artifacts, poor opening/closing frames and misleading visuals.
- Return structured review only. Do not publish or edit.
PROMPT;
    }

    private function status(
        int $score,
        int $alignment,
        int $factual,
        int $brand,
        int $platform,
        int $textSafety,
    ): string {
        if ($factual < 70 || $platform < 60 || $textSafety < 60) {
            return 'rejected';
        }

        if ($score >= 84
            && $alignment >= 80
            && $factual >= 90
            && $brand >= 78
            && $platform >= 82
            && $textSafety >= 88) {
            return 'approved';
        }

        return 'needs_revision';
    }

    private function score(mixed $value): int
    {
        return max(0, min(100, is_numeric($value) ? (int) $value : 0));
    }

    /** @return list<string> */
    private function strings(
        mixed $value,
        int $limit,
        int $maxLength,
    ): array {
        if (! is_array($value)) {
            return [];
        }

        return collect($value)
            ->filter(static fn ($item): bool =>
                is_string($item) && trim($item) !== ''
            )
            ->map(static fn (string $item): string =>
                mb_substr(trim($item), 0, $maxLength)
            )
            ->take($limit)
            ->values()
            ->all();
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

        throw new RuntimeException('Reel Critic returned no output.');
    }

    private function apiKey(): string
    {
        $key = config('social.openai.api_key');

        if (! is_string($key) || trim($key) === '') {
            throw new RuntimeException('OpenAI API key is not configured for Short-form Video Critic.');
        }

        return $key;
    }

    private function failure(
        string $prefix,
        Response $response,
    ): string {
        $details = array_values(array_filter([
            $response->json('status'),
            $response->json('incomplete_details.reason'),
            $response->json('error.code'),
            $response->json('error.type'),
            is_string($response->json('error.message'))
                ? mb_substr((string) $response->json('error.message'), 0, 500)
                : null,
        ], static fn ($value): bool =>
            is_string($value) && $value !== ''
        ));

        return $prefix.' (HTTP '.$response->status()
            .($details !== [] ? ' / '.implode(' / ', array_unique($details)) : '')
            .').';
    }
}
