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
    public function __construct(
        private readonly BuildStoryOverlayPlan $planner,
        private readonly AnalyzeStoryOverlayPlacement $placementAnalyzer,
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

        $placement = $this->placementAnalyzer->analyze(
            $tenant,
            $asset,
            $plan,
        );

        $disk = Storage::disk($asset->disk);
        if (! $disk->exists($asset->path)) {
            throw new RuntimeException(
                'Story base image is missing before overlay rendering.',
            );
        }

        $input = tempnam(sys_get_temp_dir(), 'smm-story-overlay-in-');
        $svgBase = tempnam(sys_get_temp_dir(), 'smm-story-overlay-svg-');
        $overlayBase = tempnam(sys_get_temp_dir(), 'smm-story-overlay-png-');
        $outputBase = tempnam(sys_get_temp_dir(), 'smm-story-overlay-out-');

        if ($input === false
            || $svgBase === false
            || $overlayBase === false
            || $outputBase === false) {
            throw new RuntimeException(
                'Unable to allocate Story overlay temporary files.',
            );
        }

        @unlink($svgBase);
        @unlink($overlayBase);
        @unlink($outputBase);

        $svgPath = $svgBase.'.svg';
        $overlayPath = $overlayBase.'.png';
        $outputPath = $outputBase.'.jpg';

        try {
            $bytes = $disk->get($asset->path);
            if (! is_string($bytes) || strlen($bytes) < 1024) {
                throw new RuntimeException(
                    'Story base image is unreadable before overlay rendering.',
                );
            }

            if (file_put_contents($input, $bytes) === false) {
                throw new RuntimeException(
                    'Unable to stage Story base image for overlay rendering.',
                );
            }

            $svg = $this->buildSvg(
                $plan,
                $placement,
                (string) ($asset->draft?->language ?? 'en'),
            );

            if (file_put_contents($svgPath, $svg) === false) {
                throw new RuntimeException(
                    'Unable to stage Story signature SVG.',
                );
            }

            $this->renderSvg($svgPath, $overlayPath);
            $this->composite($input, $overlayPath, $outputPath);

            $rendered = file_get_contents($outputPath);
            if (! is_string($rendered) || strlen($rendered) < 1024) {
                throw new RuntimeException(
                    'Rendered Story signature image is empty.',
                );
            }

            $imageInfo = @getimagesizefromstring($rendered);
            if (! is_array($imageInfo)
                || ($imageInfo[0] ?? 0) !== 1024
                || ($imageInfo[1] ?? 0) !== 1824) {
                throw new RuntimeException(
                    'Rendered Story signature image has invalid dimensions.',
                );
            }

            if (! $disk->put($asset->path, $rendered)) {
                throw new RuntimeException(
                    'Unable to persist rendered Story signature image.',
                );
            }

            $asset->forceFill([
                'width' => 1024,
                'height' => 1824,
                'bytes' => strlen($rendered),
                'prompt_hash' => hash(
                    'sha256',
                    (string) $asset->prompt_hash.'|'.
                    json_encode([
                        'overlay_plan' => $plan,
                        'overlay_placement' => $placement,
                    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ),
                'metadata' => [
                    ...$metadata,
                    'overlay_mode' => $mode,
                    'overlay_rendered' => true,
                    'overlay_renderer' => 'ffmpeg_svg_signature_v3',
                    'overlay_plan' => $plan,
                    'overlay_placement' => $placement,
                    'story_style_preset' =>
                        $placement['style_preset']
                        ?? ($metadata['story_style_preset']
                            ?? 'premium_editorial_signature'),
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
            @unlink($svgPath);
            @unlink($overlayPath);
            @unlink($outputPath);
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
            'placement',
            'busy',
            'crowd',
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
     * @param array<string,mixed> $placement
     */
    private function buildSvg(
        array $plan,
        array $placement,
        string $language,
    ): string {
        $style = (string) (
            $placement['style_preset']
            ?? 'premium_editorial_signature'
        );
        $anchor = (string) (
            $placement['headline_anchor']
            ?? ($style === 'premium_floral_signature'
                ? 'top_left'
                : 'top_center')
        );
        $tone = (string) ($placement['text_tone'] ?? 'dark');
        $scale = (string) ($placement['headline_scale'] ?? 'compact');
        $supportVisible = ($placement['support_position'] ?? 'under_headline')
            === 'under_headline';

        $isArmenian = preg_match('/[\x{0530}-\x{058F}]/u', implode(' ', [
            (string) ($plan['headline'] ?? ''),
            (string) ($plan['subheadline'] ?? ''),
            (string) ($plan['cta'] ?? ''),
        ])) === 1;

        $headlinePreferred = $scale === 'compact' ? 48 : 52;
        if ($isArmenian) {
            $headlinePreferred -= 4;
        }

        [$x, $textAnchor, $headlineWidth] = match ($anchor) {
            'top_right' => [944, 'end', 25],
            'top_center' => [512, 'middle', 30],
            default => [76, 'start', 25],
        };

        $headlineFit = $this->fitText(
            (string) ($plan['headline'] ?? ''),
            $headlineWidth,
            3,
            $headlinePreferred,
            38,
        );
        $headlineLines = explode("\n", $headlineFit['text']);
        $headlineLineHeight = $headlineFit['font_size'] + 10;

        $eyebrowFit = $this->fitText(
            (string) ($plan['eyebrow'] ?? ''),
            28,
            1,
            23,
            19,
        );
        $supportFit = $this->fitText(
            (string) ($plan['subheadline'] ?? ''),
            $anchor === 'top_center' ? 36 : 31,
            2,
            $isArmenian ? 26 : 28,
            21,
        );
        $ctaFit = $this->fitText(
            (string) ($plan['cta'] ?? ''),
            34,
            2,
            $isArmenian ? 26 : 28,
            21,
        );
        $handleFit = $this->fitText(
            (string) ($plan['handle'] ?? ''),
            42,
            1,
            22,
            18,
        );

        $headlineY = 165;
        $eyebrowY = 122;
        $headlineBottom = $headlineY
            + max(1, count($headlineLines)) * $headlineLineHeight;
        $supportY = $headlineBottom + 34;

        $headlineColor = $tone === 'light' ? '#FFF8F5' : '#5A3E46';
        $supportColor = $tone === 'light' ? '#FFF9F6' : '#4F4749';
        $accent = $style === 'premium_floral_signature'
            ? '#D99A9B'
            : '#C8A78C';

        $elements = [];
        $elements[] = '<defs>'
            .'<filter id="softShadow" x="-20%" y="-20%" width="140%" height="140%">'
            .'<feDropShadow dx="0" dy="2" stdDeviation="2" flood-color="#000000" flood-opacity="0.22"/>'
            .'</filter>'
            .'</defs>';

        if ($eyebrowFit['text'] !== '') {
            $elements[] = $this->svgTextBlock(
                $eyebrowFit['text'],
                $x,
                $eyebrowY,
                $textAnchor,
                'DejaVu Sans',
                $eyebrowFit['font_size'],
                $headlineColor,
                600,
                $eyebrowFit['font_size'] + 7,
                $tone === 'light',
            );
        }

        if ($headlineFit['text'] !== '') {
            $elements[] = $this->svgTextBlock(
                $headlineFit['text'],
                $x,
                $headlineY,
                $textAnchor,
                'DejaVu Serif',
                $headlineFit['font_size'],
                $headlineColor,
                700,
                $headlineLineHeight,
                $tone === 'light',
            );

            if ($style === 'premium_floral_signature'
                && $anchor === 'top_left') {
                $accentY = $headlineBottom + 8;
                $elements[] = sprintf(
                    '<line x1="76" y1="%d" x2="180" y2="%d" stroke="%s" stroke-width="3" stroke-linecap="round" opacity="0.85"/>',
                    $accentY,
                    $accentY,
                    $accent,
                );
                $elements[] = sprintf(
                    '<path d="M212 %d C238 %d 244 %d 258 %d C274 %d 298 %d 312 %d C332 %d 321 %d 305 %d" fill="none" stroke="%s" stroke-width="3" stroke-linecap="round" opacity="0.72"/>',
                    $accentY - 8,
                    $accentY - 28,
                    $accentY - 42,
                    $accentY - 26,
                    $accentY - 7,
                    $accentY + 2,
                    $accentY - 16,
                    $accentY - 38,
                    $accentY - 56,
                    $accentY - 40,
                    $accent,
                );
            }
        }

        if ($supportVisible
            && $supportFit['text'] !== ''
            && $supportY < 620) {
            $elements[] = $this->svgTextBlock(
                $supportFit['text'],
                $x,
                $supportY,
                $textAnchor,
                'DejaVu Sans',
                $supportFit['font_size'],
                $supportColor,
                400,
                $supportFit['font_size'] + 9,
                $tone === 'light',
            );
        }

        if (($plan['template'] ?? null) === 'poll_cta') {
            $elements[] = $this->pollCard(
                $plan,
                $isArmenian,
            );
        }

        if ($ctaFit['text'] !== '') {
            $ctaY = ($plan['template'] ?? null) === 'poll_cta'
                ? 1570
                : 1490;
            $elements[] = $this->ctaPill(
                $ctaFit,
                $ctaY,
            );
        }

        if ($handleFit['text'] !== '') {
            $elements[] = $this->svgTextBlock(
                $handleFit['text'],
                512,
                1718,
                'middle',
                'DejaVu Sans',
                $handleFit['font_size'],
                '#FFF9F6',
                400,
                $handleFit['font_size'] + 4,
                true,
                'letter-spacing="2"',
            );
        }

        return '<?xml version="1.0" encoding="UTF-8"?>'
            .'<svg xmlns="http://www.w3.org/2000/svg" width="1024" height="1824" viewBox="0 0 1024 1824">'
            .implode('', $elements)
            .'</svg>';
    }

    /** @param array{text:string,font_size:int} $ctaFit */
    private function ctaPill(array $ctaFit, int $y): string
    {
        $textY = $y + 73;

        return '<g>'
            .sprintf(
                '<rect x="132" y="%d" width="760" height="128" rx="64" ry="64" fill="#F2D4CD" fill-opacity="0.94"/>',
                $y,
            )
            .sprintf(
                '<circle cx="202" cy="%d" r="47" fill="#B8756C"/>',
                $y + 64,
            )
            .sprintf(
                '<path d="M181 %d L227 %d L213 %d L201 %d L194 %d Z" fill="none" stroke="#FFF9F6" stroke-width="3.4" stroke-linejoin="round" stroke-linecap="round"/>',
                $y + 57,
                $y + 43,
                $y + 84,
                $y + 68,
                $y + 77,
            )
            .$this->svgTextBlock(
                $ctaFit['text'],
                270,
                $textY,
                'start',
                'DejaVu Sans',
                $ctaFit['font_size'],
                '#5A3E46',
                500,
                $ctaFit['font_size'] + 7,
                false,
            )
            .'</g>';
    }

    /** @param array<string,mixed> $plan */
    private function pollCard(array $plan, bool $isArmenian): string
    {
        $questionFit = $this->fitText(
            (string) ($plan['poll_question'] ?? ''),
            34,
            2,
            $isArmenian ? 24 : 26,
            20,
        );
        $options = array_values(array_filter(
            is_array($plan['poll_options'] ?? null)
                ? $plan['poll_options']
                : [],
            static fn ($value): bool =>
                is_string($value) && trim($value) !== '',
        ));

        if ($questionFit['text'] === '' || count($options) < 2) {
            return '';
        }

        $left = $this->fitText((string) $options[0], 16, 1, 23, 18);
        $right = $this->fitText((string) $options[1], 16, 1, 23, 18);

        return '<g>'
            .'<rect x="132" y="1205" width="760" height="255" rx="34" ry="34" fill="#FFF8F3" fill-opacity="0.91"/>'
            .$this->svgTextBlock(
                $questionFit['text'],
                512,
                1260,
                'middle',
                'DejaVu Serif',
                $questionFit['font_size'],
                '#5A3E46',
                600,
                $questionFit['font_size'] + 7,
                false,
            )
            .'<rect x="170" y="1352" width="315" height="72" rx="36" ry="36" fill="#EAB9BC" fill-opacity="0.92"/>'
            .'<rect x="539" y="1352" width="315" height="72" rx="36" ry="36" fill="#F3E4DE" fill-opacity="0.96"/>'
            .$this->svgTextBlock(
                $left['text'],
                327,
                1398,
                'middle',
                'DejaVu Sans',
                $left['font_size'],
                '#5A3E46',
                600,
                $left['font_size'] + 4,
                false,
            )
            .$this->svgTextBlock(
                $right['text'],
                697,
                1398,
                'middle',
                'DejaVu Sans',
                $right['font_size'],
                '#5A3E46',
                600,
                $right['font_size'] + 4,
                false,
            )
            .'</g>';
    }

    private function svgTextBlock(
        string $text,
        int $x,
        int $y,
        string $anchor,
        string $fontFamily,
        int $fontSize,
        string $fill,
        int $fontWeight,
        int $lineHeight,
        bool $shadow,
        string $extra = '',
    ): string {
        $lines = explode("\n", $text);
        $attrs = $shadow
            ? ' paint-order="stroke" stroke="#000000" stroke-opacity="0.22" stroke-width="1.2"'
            : '';

        $parts = [];
        foreach ($lines as $index => $line) {
            if ($line === '') {
                continue;
            }

            $parts[] = sprintf(
                '<text x="%d" y="%d" text-anchor="%s" font-family="%s" font-size="%d" font-weight="%d" fill="%s"%s %s>%s</text>',
                $x,
                $y + ($index * $lineHeight),
                $anchor,
                $this->xml($fontFamily),
                $fontSize,
                $fontWeight,
                $fill,
                $attrs,
                $extra,
                $this->xml($line),
            );
        }

        return implode('', $parts);
    }

    private function renderSvg(string $svgPath, string $overlayPath): void
    {
        $process = new Process([
            'ffmpeg',
            '-hide_banner',
            '-loglevel', 'error',
            '-i', $svgPath,
            '-frames:v', '1',
            '-pix_fmt', 'rgba',
            '-y',
            $overlayPath,
        ]);
        $process->setTimeout(60);
        $process->run();

        if (! $process->isSuccessful()
            || ! is_file($overlayPath)
            || filesize($overlayPath) < 1024) {
            throw new RuntimeException(
                'Story SVG rasterization failed: '.
                mb_substr(trim($process->getErrorOutput()), 0, 1200),
            );
        }
    }

    private function composite(
        string $input,
        string $overlay,
        string $output,
    ): void {
        $process = new Process([
            'ffmpeg',
            '-hide_banner',
            '-loglevel', 'error',
            '-i', $input,
            '-i', $overlay,
            '-filter_complex',
            '[0:v][1:v]overlay=0:0:format=auto',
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
                'Story signature compositing failed: '.
                mb_substr(trim($process->getErrorOutput()), 0, 1200),
            );
        }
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

    private function xml(string $value): string
    {
        return htmlspecialchars(
            $value,
            ENT_QUOTES | ENT_XML1,
            'UTF-8',
        );
    }
}
