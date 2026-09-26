<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialVisualAsset;
use App\Models\Tenant;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\Process\Process;

final class RenderStoryOverlayAsset
{
    private const SERIF_BOLD = '/usr/share/fonts/dejavu/DejaVuSerif-Bold.ttf';
    private const SANS = '/usr/share/fonts/dejavu/DejaVuSans.ttf';
    private const SANS_BOLD = '/usr/share/fonts/dejavu/DejaVuSans-Bold.ttf';

    public function __construct(
        private readonly BuildStoryOverlayPlan $planner,
    ) {}

    public function render(
        Tenant $tenant,
        SocialVisualAsset $asset,
        string $mode = 'auto',
    ): SocialVisualAsset {
        if ($asset->tenant_id !== $tenant->id
            || $asset->asset_type !== 'image'
            || $asset->purpose !== 'story_image') {
            return $asset;
        }

        $metadata = is_array($asset->metadata) ? $asset->metadata : [];
        if (($metadata['overlay_rendered'] ?? false) === true) {
            return $asset;
        }

        $asset->loadMissing(['draft', 'supersedes']);
        $plan = $this->shouldRegeneratePlan($asset)
            ? $this->planner->build($tenant, $asset, $mode)
            : ($this->existingPlan($asset)
                ?? $this->planner->build($tenant, $asset, $mode));

        if (($plan['template'] ?? 'none') === 'none'
            || ! $this->hasRenderableCopy($plan)) {
            $asset->forceFill([
                'metadata' => [
                    ...$metadata,
                    'overlay_mode' => $mode,
                    'overlay_rendered' => false,
                    'overlay_plan' => $plan,
                    'text_policy' => 'textless_base_image',
                ],
            ])->save();

            return $asset->refresh();
        }

        foreach ([self::SERIF_BOLD, self::SANS, self::SANS_BOLD] as $font) {
            if (! is_file($font)) {
                throw new RuntimeException('Story overlay font is unavailable: '.$font);
            }
        }

        $disk = Storage::disk($asset->disk);
        if (! $disk->exists($asset->path)) {
            throw new RuntimeException('Story base image is missing before overlay rendering.');
        }

        $input = tempnam(sys_get_temp_dir(), 'smm-story-overlay-in-');
        $outputBase = tempnam(sys_get_temp_dir(), 'smm-story-overlay-out-');

        if ($input === false || $outputBase === false) {
            throw new RuntimeException('Unable to allocate Story overlay temporary files.');
        }

        @unlink($outputBase);
        $output = $outputBase.'.jpg';
        $textFiles = [];

        try {
            $bytes = $disk->get($asset->path);
            if (! is_string($bytes) || strlen($bytes) < 1024) {
                throw new RuntimeException('Story base image is unreadable before overlay rendering.');
            }

            if (file_put_contents($input, $bytes) === false) {
                throw new RuntimeException('Unable to stage Story base image for overlay rendering.');
            }

            $filters = $this->filters($plan, $textFiles);

            if ($filters === []) {
                return $asset;
            }

            $process = new Process([
                'ffmpeg',
                '-hide_banner',
                '-loglevel', 'error',
                '-i', $input,
                '-vf', implode(',', $filters),
                '-frames:v', '1',
                '-q:v', '2',
                '-y',
                $output,
            ]);
            $process->setTimeout(90);
            $process->run();

            if (! $process->isSuccessful()
                || ! is_file($output)
                || filesize($output) < 1024) {
                throw new RuntimeException(
                    'FFmpeg Story overlay rendering failed: '.
                    mb_substr(trim($process->getErrorOutput()), 0, 1200),
                );
            }

            $rendered = file_get_contents($output);
            if (! is_string($rendered) || strlen($rendered) < 1024) {
                throw new RuntimeException('Rendered Story overlay image is empty.');
            }

            $imageInfo = @getimagesizefromstring($rendered);
            if (! is_array($imageInfo)
                || ($imageInfo[0] ?? 0) < 1
                || ($imageInfo[1] ?? 0) < 1) {
                throw new RuntimeException('Rendered Story overlay image is unreadable.');
            }

            if (! $disk->put($asset->path, $rendered)) {
                throw new RuntimeException('Unable to persist rendered Story overlay image.');
            }

            $asset->forceFill([
                'width' => (int) $imageInfo[0],
                'height' => (int) $imageInfo[1],
                'bytes' => strlen($rendered),
                'prompt_hash' => hash(
                    'sha256',
                    (string) $asset->prompt_hash.'|'.
                    json_encode(
                        $plan,
                        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
                    ),
                ),
                'metadata' => [
                    ...$metadata,
                    'overlay_mode' => $mode,
                    'overlay_rendered' => true,
                    'overlay_renderer' => 'ffmpeg_drawtext_v2',
                    'overlay_plan' => $plan,
                    'text_policy' => 'verified_story_overlay',
                    'story_safe_zones' => [
                        'top_reserved_px' => 105,
                        'bottom_reserved_px' => 70,
                    ],
                ],
            ])->save();

            return $asset->refresh();
        } finally {
            @unlink($input);
            @unlink($output);
            foreach ($textFiles as $textFile) {
                @unlink($textFile);
            }
        }
    }

    /** @return array<string,mixed>|null */
    private function existingPlan(SocialVisualAsset $asset): ?array
    {
        $supersedes = $asset->supersedes;
        if (! $supersedes || ! is_array($supersedes->metadata)) {
            return null;
        }

        $plan = $supersedes->metadata['overlay_plan'] ?? null;

        return is_array($plan) ? $plan : null;
    }

    private function shouldRegeneratePlan(SocialVisualAsset $asset): bool
    {
        $metadata = is_array($asset->metadata) ? $asset->metadata : [];
        $feedback = $metadata['revision_feedback'] ?? [];

        if (! is_array($feedback) || $feedback === []) {
            return false;
        }

        $text = mb_strtolower(json_encode(
            $feedback,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        ) ?: '');

        foreach ([
            'text',
            'copy',
            'wording',
            'headline',
            'cta',
            'overlay',
            'grammar',
            'awkward',
            'clipped',
            'truncated',
            'readability',
            'misspell',
            'incomplete',
        ] as $needle) {
            if (str_contains($text, $needle)) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string,mixed> $plan */
    private function hasRenderableCopy(array $plan): bool
    {
        foreach ([
            'eyebrow',
            'headline',
            'subheadline',
            'cta',
            'handle',
            'poll_question',
        ] as $key) {
            if (is_string($plan[$key] ?? null)
                && trim((string) $plan[$key]) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string,mixed> $plan
     * @param list<string> $textFiles
     * @return list<string>
     */
    private function filters(array $plan, array &$textFiles): array
    {
        $template = (string) ($plan['template'] ?? 'headline_cta');
        $filters = [];

        $eyebrowFit = $this->fitText((string) ($plan['eyebrow'] ?? ''), 24, 1, 25, 21);
        $headlineFit = $this->fitText((string) ($plan['headline'] ?? ''), 24, 2, 58, 46);
        $subheadlineFit = $this->fitText((string) ($plan['subheadline'] ?? ''), 38, 3, 28, 22);
        $ctaFit = $this->fitText((string) ($plan['cta'] ?? ''), 36, 2, 29, 23);
        $handleFit = $this->fitText((string) ($plan['handle'] ?? ''), 40, 1, 23, 19);

        $eyebrow = $eyebrowFit['text'];
        $headline = $headlineFit['text'];
        $subheadline = $subheadlineFit['text'];
        $cta = $ctaFit['text'];
        $handle = $handleFit['text'];

        if ($eyebrow !== '') {
            $filters[] = $this->drawText(
                $eyebrow,
                self::SANS_BOLD,
                $eyebrowFit['font_size'],
                '0x2D2322',
                '(w-text_w)/2',
                '125',
                $textFiles,
                [
                    'box' => '1',
                    'boxcolor' => '0xFFF7F1@0.74',
                    'boxborderw' => '12',
                ],
            );
        }

        if ($headline !== '') {
            $filters[] = $this->drawText(
                $headline,
                self::SERIF_BOLD,
                $template === 'minimal_premium'
                    ? max(44, $headlineFit['font_size'] - 2)
                    : $headlineFit['font_size'],
                'white',
                '(w-text_w)/2',
                $eyebrow !== '' ? '220' : '160',
                $textFiles,
                [
                    'line_spacing' => '8',
                    'box' => '1',
                    'boxcolor' => '0x2B2020@0.16',
                    'boxborderw' => '12',
                    'shadowcolor' => 'black@0.65',
                    'shadowx' => '2',
                    'shadowy' => '2',
                ],
            );
        }

        if ($subheadline !== '' && $template !== 'minimal_premium') {
            $filters[] = $this->drawText(
                $subheadline,
                self::SANS,
                $subheadlineFit['font_size'],
                'white',
                '(w-text_w)/2',
                '455',
                $textFiles,
                [
                    'line_spacing' => '7',
                    'box' => '1',
                    'boxcolor' => '0x2B2020@0.12',
                    'boxborderw' => '10',
                    'shadowcolor' => 'black@0.55',
                    'shadowx' => '2',
                    'shadowy' => '2',
                ],
            );
        }

        if ($template === 'poll_cta') {
            $pollQuestionFit = $this->fitText(
                (string) ($plan['poll_question'] ?? ''),
                34,
                2,
                28,
                22,
            );
            $pollQuestion = $pollQuestionFit['text'];
            $options = collect(is_array($plan['poll_options'] ?? null)
                ? $plan['poll_options']
                : [])
                ->filter(static fn ($value): bool => is_string($value) && trim($value) !== '')
                ->values();

            if ($pollQuestion !== '' && $options->count() >= 2) {
                $filters[] = 'drawbox=x=120:y=1248:w=784:h=286:color=0xFFF7F1@0.74:t=fill';
                $filters[] = $this->drawText(
                    $pollQuestion,
                    self::SERIF_BOLD,
                    $pollQuestionFit['font_size'],
                    '0x2D2322',
                    '(w-text_w)/2',
                    '1280',
                    $textFiles,
                    ['line_spacing' => '5'],
                );
                $filters[] = 'drawbox=x=158:y=1392:w=322:h=96:color=0xEFB8C8@0.76:t=fill';
                $filters[] = 'drawbox=x=544:y=1392:w=322:h=96:color=white@0.78:t=fill';
                $filters[] = $this->drawText(
                    $this->fitText((string) $options[0], 16, 1, 26, 21)['text'],
                    self::SANS_BOLD,
                    $this->fitText((string) $options[0], 16, 1, 26, 21)['font_size'],
                    '0x5A2B32',
                    '315-text_w/2',
                    '1426',
                    $textFiles,
                );
                $filters[] = $this->drawText(
                    $this->fitText((string) $options[1], 16, 1, 26, 21)['text'],
                    self::SANS_BOLD,
                    $this->fitText((string) $options[1], 16, 1, 26, 21)['font_size'],
                    '0x3A3032',
                    '709-text_w/2',
                    '1426',
                    $textFiles,
                );
            }
        }

        if ($cta !== '') {
            $ctaY = $template === 'poll_cta' ? 1580 : 1510;
            $filters[] = sprintf(
                'drawbox=x=172:y=%d:w=680:h=112:color=0x6A3F48@0.70:t=fill',
                $ctaY,
            );
            $filters[] = $this->drawText(
                $cta,
                self::SERIF_BOLD,
                $ctaFit['font_size'],
                'white',
                '(w-text_w)/2',
                (string) ($ctaY + 34),
                $textFiles,
                [
                    'line_spacing' => '4',
                    'shadowcolor' => 'black@0.28',
                    'shadowx' => '1',
                    'shadowy' => '1',
                ],
            );
        }

        if ($handle !== '') {
            $filters[] = $this->drawText(
                $handle,
                self::SANS,
                $handleFit['font_size'],
                'white',
                '(w-text_w)/2',
                '1715',
                $textFiles,
                [
                    'box' => '1',
                    'boxcolor' => 'black@0.18',
                    'boxborderw' => '8',
                    'shadowcolor' => 'black@0.5',
                    'shadowx' => '1',
                    'shadowy' => '1',
                ],
            );
        }

        return $filters;
    }

    /**
     * @param list<string> $textFiles
     * @param array<string,string> $options
     */
    private function drawText(
        string $text,
        string $font,
        int $fontSize,
        string $fontColor,
        string $x,
        string $y,
        array &$textFiles,
        array $options = [],
    ): string {
        $file = tempnam(sys_get_temp_dir(), 'smm-story-text-');
        if ($file === false || file_put_contents($file, $text) === false) {
            throw new RuntimeException('Unable to stage Story overlay text.');
        }
        $textFiles[] = $file;

        $parts = [
            'drawtext=fontfile='.$font,
            'textfile='.$file,
            'fontcolor='.$fontColor,
            'fontsize='.$fontSize,
            'x='.$x,
            'y='.$y,
        ];

        foreach ($options as $key => $value) {
            $parts[] = $key.'='.$value;
        }

        return implode(':', $parts);
    }

    /** @return array{text:string,font_size:int} */
    private function fitText(
        string $text,
        int $baseWidth,
        int $maxLines,
        int $preferredFontSize,
        int $minimumFontSize,
    ): array {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);

        if ($text === '') {
            return ['text' => '', 'font_size' => $preferredFontSize];
        }

        for (
            $fontSize = $preferredFontSize;
            $fontSize >= $minimumFontSize;
            $fontSize -= 2
        ) {
            $effectiveWidth = max(
                1,
                (int) floor(
                    $baseWidth * ($preferredFontSize / max(1, $fontSize)),
                ),
            );
            [$wrapped, $overflow] = $this->wrapAll(
                $text,
                $effectiveWidth,
                $maxLines,
            );

            if (! $overflow) {
                return [
                    'text' => $wrapped,
                    'font_size' => $fontSize,
                ];
            }
        }

        throw new RuntimeException(
            'Story overlay copy cannot fit safely without truncation.',
        );
    }

    /** @return array{0:string,1:bool} */
    private function wrapAll(
        string $text,
        int $maxWidth,
        int $maxLines,
    ): array {
        $words = preg_split('/\s+/u', $text) ?: [];
        $lines = [];
        $line = '';

        foreach ($words as $word) {
            if ($line === ''
                && mb_strwidth($word, 'UTF-8') > $maxWidth) {
                return ['', true];
            }

            $candidate = $line === '' ? $word : $line.' '.$word;

            if (mb_strwidth($candidate, 'UTF-8') <= $maxWidth) {
                $line = $candidate;
                continue;
            }

            $lines[] = $line;
            $line = $word;

            if (count($lines) >= $maxLines) {
                return [implode("\n", $lines), true];
            }
        }

        if ($line !== '') {
            $lines[] = $line;
        }

        return [
            implode("\n", array_slice($lines, 0, $maxLines)),
            count($lines) > $maxLines,
        ];
    }
}
