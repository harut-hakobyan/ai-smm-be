<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialVisualAsset;
use App\Models\Tenant;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

final class RenderStoryOverlayAsset
{
    private const SERIF_BOLD = '/usr/share/fonts/dejavu/DejaVuSerif-Bold.ttf';
    private const SANS = '/usr/share/fonts/dejavu/DejaVuSans.ttf';
    private const SANS_BOLD = '/usr/share/fonts/dejavu/DejaVuSans-Bold.ttf';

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

        if (! extension_loaded('gd')
            || ! function_exists('imagettftext')) {
            throw new RuntimeException(
                'Story signature rendering requires GD with FreeType support.',
            );
        }

        foreach ([self::SERIF_BOLD, self::SANS, self::SANS_BOLD] as $font) {
            if (! is_file($font)) {
                throw new RuntimeException(
                    'Story signature font is unavailable: '.$font,
                );
            }
        }

        $metadata = is_array($asset->metadata) ? $asset->metadata : [];
        if (($metadata['overlay_rendered'] ?? false) === true) {
            return $asset;
        }

        $asset->loadMissing(['draft', 'supersedes']);
        $aiDesignSkeleton = ($metadata['ai_design_skeleton'] ?? false) === true;
        $currentPlan = is_array($metadata['overlay_plan'] ?? null)
            ? $metadata['overlay_plan']
            : null;
        $plan = $this->shouldRegeneratePlan($asset)
            ? $this->planner->build($tenant, $asset, $mode)
            : ($currentPlan
                ?? $this->existingPlan($asset)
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

        $bytes = $disk->get($asset->path);
        if (! is_string($bytes) || strlen($bytes) < 1024) {
            throw new RuntimeException(
                'Story base image is unreadable before overlay rendering.',
            );
        }

        $image = @imagecreatefromstring($bytes);
        if (! $image) {
            throw new RuntimeException(
                'Unable to decode Story base image for signature rendering.',
            );
        }

        try {
            $canvas = $this->normalizeCanvas($image);
            if ($canvas !== $image) {
                imagedestroy($image);
                $image = $canvas;
            }

            imagealphablending($image, true);
            imagesavealpha($image, true);

            if ($aiDesignSkeleton) {
                $this->drawAiDesignText(
                    $image,
                    $plan,
                    $placement,
                    (string) ($asset->draft?->language ?? 'en'),
                );
            } else {
                $this->drawSignature(
                    $image,
                    $plan,
                    $placement,
                    (string) ($asset->draft?->language ?? 'en'),
                );
            }

            ob_start();
            $saved = imagejpeg($image, null, 92);
            $rendered = ob_get_clean();

            if (! $saved
                || ! is_string($rendered)
                || strlen($rendered) < 1024) {
                throw new RuntimeException(
                    'Unable to encode rendered Story signature image.',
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
                    'overlay_renderer' => $aiDesignSkeleton
                        ? 'gd_ai_design_text_v1'
                        : 'gd_signature_v3',
                    'overlay_plan' => $plan,
                    'overlay_placement' => $placement,
                    'story_style_preset' =>
                        $placement['style_preset']
                        ?? ($metadata['story_style_preset']
                            ?? 'premium_editorial_signature'),
                    'text_policy' => 'verified_story_overlay',
                    'final_render_provider' => $aiDesignSkeleton
                        ? 'openai_image_plus_gd_text'
                        : ($metadata['final_render_provider'] ?? 'local_renderer'),
                    'ai_design_text_applied' => $aiDesignSkeleton,
                    'story_safe_zones' => [
                        'top_reserved_px' => 105,
                        'bottom_reserved_px' => 70,
                    ],
                ],
            ])->save();

            return $asset->refresh();
        } finally {
            if (is_resource($image) || $image instanceof \GdImage) {
                imagedestroy($image);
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
            'placement',
            'busy',
            'crowd',
            'subject',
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

    /** @param \GdImage|resource $image
     *  @param array<string,mixed> $plan
     *  @param array<string,mixed> $placement
     */
    private function drawAiDesignText(
        $image,
        array $plan,
        array $placement,
        string $language,
    ): void {
        $tone = (string) ($placement['text_tone'] ?? 'dark');
        $isArmenian = preg_match('/[\x{0530}-\x{058F}]/u', implode(' ', [
            (string) ($plan['headline'] ?? ''),
            (string) ($plan['subheadline'] ?? ''),
            (string) ($plan['cta'] ?? ''),
        ])) === 1;

        $headlineRegion = $this->pixelRegion(
            $placement['negative_space_region'] ?? [],
            ['x' => 70, 'y' => 120, 'width' => 650, 'height' => 360],
        );
        $ctaRegion = $this->pixelRegion(
            $placement['cta_region'] ?? [],
            ['x' => 260, 'y' => 1490, 'width' => 560, 'height' => 130],
        );
        $handleRegion = $this->pixelRegion(
            $placement['handle_region'] ?? [],
            ['x' => 300, 'y' => 1690, 'width' => 424, 'height' => 75],
        );

        $headlineColor = $this->color(
            $image,
            $tone === 'light' ? '#FFF8F5' : '#8B4E54',
            1.0,
        );
        $bodyColor = $this->color(
            $image,
            $tone === 'light' ? '#FFF9F6' : '#4F4749',
            1.0,
        );
        $ctaColor = $this->color($image, '#5A3E46', 1.0);
        $handleColor = $this->color($image, '#5A3E46', 0.98);
        $shadow = $tone === 'light'
            ? $this->color($image, '#000000', 0.24)
            : null;

        $headlineFit = $this->fitRequiredText(
            (string) ($plan['headline'] ?? ''),
            self::SERIF_BOLD,
            max(260, $headlineRegion['width']),
            3,
            $isArmenian ? 48 : 54,
            $isArmenian ? 28 : 30,
            $this->safeHeadlineFallback($language),
        );

        $headlineY = $headlineRegion['y']
            + max(
                $headlineFit['font_size'] + 12,
                (int) round($headlineRegion['height'] * 0.28),
            );
        $this->drawTextBlock(
            $image,
            $headlineFit['text'],
            $headlineRegion['x'] + (int) round($headlineRegion['width'] / 2),
            $headlineY,
            'center',
            self::SERIF_BOLD,
            $headlineFit['font_size'],
            $headlineColor,
            $shadow,
            $headlineFit['font_size'] + 11,
        );

        $headlineLines = max(1, count(explode("\n", $headlineFit['text'])));
        $supportTop = $headlineY
            + ($headlineLines * ($headlineFit['font_size'] + 11))
            + 24;
        $supportAvailable = max(
            0,
            ($headlineRegion['y'] + $headlineRegion['height']) - $supportTop,
        );

        if (($placement['support_position'] ?? 'under_headline') === 'under_headline'
            && $supportAvailable >= 42) {
            $supportFit = $this->fitOptionalText(
                (string) ($plan['subheadline'] ?? ''),
                self::SANS,
                max(260, $headlineRegion['width'] - 40),
                $isArmenian ? 3 : 2,
                $isArmenian ? 24 : 27,
                16,
            );

            if ($supportFit['text'] !== '') {
                $this->drawTextBlock(
                    $image,
                    $supportFit['text'],
                    $headlineRegion['x']
                        + (int) round($headlineRegion['width'] / 2),
                    $supportTop,
                    'center',
                    self::SANS,
                    $supportFit['font_size'],
                    $bodyColor,
                    $shadow,
                    $supportFit['font_size'] + 8,
                );
            }
        }

        $ctaFit = $this->fitRequiredText(
            (string) ($plan['cta'] ?? ''),
            self::SANS,
            max(220, $ctaRegion['width']),
            2,
            $isArmenian ? 25 : 28,
            16,
            $this->safeCtaFallback($language),
        );
        $ctaLines = max(1, count(explode("\n", $ctaFit['text'])));
        $ctaBlockHeight = $ctaLines * ($ctaFit['font_size'] + 7);
        $ctaBaseline = $ctaRegion['y']
            + (int) round(($ctaRegion['height'] - $ctaBlockHeight) / 2)
            + $ctaFit['font_size'];

        $this->drawTextBlock(
            $image,
            $ctaFit['text'],
            $ctaRegion['x'] + (int) round($ctaRegion['width'] / 2),
            $ctaBaseline,
            'center',
            self::SANS,
            $ctaFit['font_size'],
            $ctaColor,
            null,
            $ctaFit['font_size'] + 7,
        );

        $handleFit = $this->fitOptionalText(
            (string) ($plan['handle'] ?? ''),
            self::SANS,
            max(220, $handleRegion['width']),
            1,
            21,
            14,
        );
        if ($handleFit['text'] !== '') {
            $this->drawTextBlock(
                $image,
                $handleFit['text'],
                $handleRegion['x']
                    + (int) round($handleRegion['width'] / 2),
                $handleRegion['y']
                    + (int) round($handleRegion['height'] * 0.68),
                'center',
                self::SANS,
                $handleFit['font_size'],
                $handleColor,
                null,
                $handleFit['font_size'] + 4,
            );
        }

        if (($plan['template'] ?? null) === 'poll_cta') {
            $this->drawAiPollText($image, $plan, $isArmenian);
        }
    }

    /** @param \GdImage|resource $image
     *  @param array<string,mixed> $plan
     */
    private function drawAiPollText(
        $image,
        array $plan,
        bool $isArmenian,
    ): void {
        $question = $this->fitOptionalText(
            (string) ($plan['poll_question'] ?? ''),
            self::SERIF_BOLD,
            620,
            2,
            $isArmenian ? 23 : 25,
            16,
        );
        $options = array_values(array_filter(
            is_array($plan['poll_options'] ?? null)
                ? $plan['poll_options']
                : [],
            static fn ($value): bool =>
                is_string($value) && trim($value) !== '',
        ));

        if ($question['text'] === '' || count($options) < 2) {
            return;
        }

        $color = $this->color($image, '#5A3E46', 1.0);
        $this->drawTextBlock(
            $image,
            $question['text'],
            512,
            1280,
            'center',
            self::SERIF_BOLD,
            $question['font_size'],
            $color,
            null,
            $question['font_size'] + 7,
        );

        foreach ([[0, 327], [1, 697]] as [$index, $x]) {
            $fit = $this->fitOptionalText(
                (string) $options[$index],
                self::SANS_BOLD,
                255,
                1,
                21,
                14,
            );
            $this->drawTextBlock(
                $image,
                $fit['text'],
                $x,
                1400,
                'center',
                self::SANS_BOLD,
                $fit['font_size'],
                $color,
                null,
                $fit['font_size'] + 4,
            );
        }
    }

    /** @param array<string,mixed> $region
     *  @param array{x:int,y:int,width:int,height:int} $fallback
     *  @return array{x:int,y:int,width:int,height:int}
     */
    private function pixelRegion(
        array $region,
        array $fallback,
    ): array {
        if (($region['width'] ?? 0) <= 0
            || ($region['height'] ?? 0) <= 0) {
            return $fallback;
        }

        return [
            'x' => (int) round(max(0, min(1000, (int) ($region['x'] ?? 0))) * 1.024),
            'y' => (int) round(max(0, min(1000, (int) ($region['y'] ?? 0))) * 1.824),
            'width' => (int) round(max(1, min(1000, (int) ($region['width'] ?? 0))) * 1.024),
            'height' => (int) round(max(1, min(1000, (int) ($region['height'] ?? 0))) * 1.824),
        ];
    }

    /** @param \GdImage|resource $image
     *  @param array<string,mixed> $plan
     *  @param array<string,mixed> $placement
     */
    private function drawSignature(
        $image,
        array $plan,
        array $placement,
        string $language,
    ): void {
        $style = (string) (
            $placement['style_preset']
            ?? 'premium_editorial_signature'
        );
        $tone = (string) ($placement['text_tone'] ?? 'dark');
        $anchor = (string) (
            $placement['headline_anchor']
            ?? ($style === 'premium_floral_signature'
                ? 'top_left'
                : 'top_center')
        );
        $scale = (string) ($placement['headline_scale'] ?? 'compact');
        $supportVisible = ($placement['support_position'] ?? 'under_headline')
            === 'under_headline';

        $signature = $this->signatureSpec($placement);
        $isArmenian = preg_match('/[\x{0530}-\x{058F}]/u', implode(' ', [
            (string) ($plan['headline'] ?? ''),
            (string) ($plan['subheadline'] ?? ''),
            (string) ($plan['cta'] ?? ''),
        ])) === 1;

        $region = is_array($placement['negative_space_region'] ?? null)
            ? $placement['negative_space_region']
            : [];

        $regionX = (int) round(
            max(0, min(1000, (int) ($region['x'] ?? 50))) * 1.024,
        );
        $regionY = (int) round(
            max(0, min(1000, (int) ($region['y'] ?? 70))) * 1.824,
        );
        $regionWidth = (int) round(
            max(200, min(1000, (int) ($region['width'] ?? 500))) * 1.024,
        );

        $headlineY = max(155, min(490, $regionY + 68));
        $headlinePreferred = $scale === 'compact' ? 48 : 52;
        if ($isArmenian) {
            $headlinePreferred -= 4;
        }

        [$headlineX, $align] = match ($anchor) {
            'top_right' => [
                min(952, max(600, $regionX + $regionWidth - 22)),
                'right',
            ],
            'top_center' => [
                max(300, min(724, $regionX + (int) round($regionWidth / 2))),
                'center',
            ],
            default => [
                max(72, min(420, $regionX + 22)),
                'left',
            ],
        };

        $headlinePixelWidth = max(
            340,
            min(650, $regionWidth - 44),
        );
        if ($anchor === 'top_center') {
            $headlinePixelWidth = max($headlinePixelWidth, 520);
        }

        $headlineFit = $this->fitRequiredText(
            (string) ($plan['headline'] ?? ''),
            self::SERIF_BOLD,
            $headlinePixelWidth,
            3,
            $headlinePreferred,
            $isArmenian ? 28 : 30,
            $this->safeHeadlineFallback($language),
        );
        $eyebrowFit = $this->fitOptionalText(
            (string) ($plan['eyebrow'] ?? ''),
            self::SANS_BOLD,
            min(520, $headlinePixelWidth),
            1,
            22,
            16,
        );
        $supportFit = $this->fitOptionalText(
            (string) ($plan['subheadline'] ?? ''),
            self::SANS,
            min(620, $headlinePixelWidth + 70),
            $isArmenian ? 3 : 2,
            $isArmenian ? 25 : 27,
            17,
        );
        $ctaFit = $this->fitRequiredText(
            (string) ($plan['cta'] ?? ''),
            self::SANS,
            540,
            2,
            $isArmenian ? 25 : 27,
            17,
            $this->safeCtaFallback($language),
        );
        $handleFit = $this->fitOptionalText(
            (string) ($plan['handle'] ?? ''),
            self::SANS,
            760,
            1,
            21,
            15,
        );

        $headlineColor = $this->color(
            $image,
            $tone === 'light' ? '#FFF8F5' : '#5A3E46',
            1.0,
        );
        $supportColor = $this->color(
            $image,
            $tone === 'light' ? '#FFF9F6' : '#4F4749',
            0.98,
        );
        $shadowColor = $this->color($image, '#000000', 0.28);
        $accentColor = $this->color(
            $image,
            $style === 'premium_floral_signature'
                ? '#D99A9B'
                : '#C8A78C',
            0.9,
        );

        if ($eyebrowFit['text'] !== '') {
            $this->drawTextBlock(
                $image,
                $eyebrowFit['text'],
                $headlineX,
                max(120, $headlineY - 48),
                $align,
                self::SANS_BOLD,
                $eyebrowFit['font_size'],
                $headlineColor,
                $tone === 'light' ? $shadowColor : null,
                $eyebrowFit['font_size'] + 7,
            );
        }

        $headlineLineHeight = $headlineFit['font_size'] + 10;
        $headlineLines = explode("\n", $headlineFit['text']);

        if ($headlineFit['text'] !== '') {
            $this->drawTextBlock(
                $image,
                $headlineFit['text'],
                $headlineX,
                $headlineY,
                $align,
                self::SERIF_BOLD,
                $headlineFit['font_size'],
                $headlineColor,
                $tone === 'light' ? $shadowColor : null,
                $headlineLineHeight,
            );
        }

        $headlineBottom = $headlineY
            + max(1, count($headlineLines)) * $headlineLineHeight;

        if ($style === 'premium_floral_signature'
            && $anchor === 'top_left'
            && $headlineFit['text'] !== '') {
            imageline(
                $image,
                $headlineX,
                $headlineBottom + 8,
                $headlineX + 94,
                $headlineBottom + 8,
                $accentColor,
            );

            $heart = '♡';
            imagettftext(
                $image,
                42,
                -8,
                $headlineX + 150,
                $headlineBottom + 26,
                $accentColor,
                self::SANS,
                $heart,
            );
        }

        $supportY = $headlineBottom + 56;
        if ($supportVisible
            && $supportFit['text'] !== ''
            && $supportY < 640) {
            $this->drawTextBlock(
                $image,
                $supportFit['text'],
                $headlineX,
                $supportY,
                $align,
                self::SANS,
                $supportFit['font_size'],
                $supportColor,
                $tone === 'light' ? $shadowColor : null,
                $supportFit['font_size'] + 9,
            );
        }

        if (($plan['template'] ?? null) === 'poll_cta') {
            $this->drawPollCard(
                $image,
                $plan,
                $isArmenian,
                $signature,
            );
        }

        if ($ctaFit['text'] !== '') {
            $ctaY = ($plan['template'] ?? null) === 'poll_cta'
                ? 1570
                : $signature['cta_y'];
            $this->drawCtaPill(
                $image,
                $ctaFit,
                $ctaY,
                $signature,
            );
        }

        if ($handleFit['text'] !== '') {
            $handleColor = $this->color($image, '#FFF9F6', 0.98);
            $handleShadow = $this->color($image, '#000000', 0.32);
            $this->drawTextBlock(
                $image,
                $handleFit['text'],
                512,
                1752,
                'center',
                self::SANS,
                $handleFit['font_size'],
                $handleColor,
                $handleShadow,
                $handleFit['font_size'] + 4,
            );
        }
    }

    /** @param array<string,mixed> $placement
     *  @return array<string,mixed>
     */
    private function signatureSpec(array $placement): array
    {
        $style = (string) (
            $placement['style_preset']
            ?? 'premium_editorial_signature'
        );

        return [
            'style' => $style,
            'cta_x' => 132,
            'cta_y' => 1490,
            'cta_width' => 760,
            'cta_height' => 128,
            'cta_radius' => 64,
            'cta_fill' => $style === 'premium_floral_signature'
                ? '#F2D4CD'
                : '#E7DBCF',
            'cta_circle_fill' => $style === 'premium_floral_signature'
                ? '#B8756C'
                : '#9A7E69',
            'cta_text' => '#5A3E46',
        ];
    }

    /** @param \GdImage|resource $image
     *  @param array{text:string,font_size:int} $ctaFit
     *  @param array<string,mixed> $signature
     */
    private function drawCtaPill(
        $image,
        array $ctaFit,
        int $y,
        array $signature,
    ): void {
        $x = (int) $signature['cta_x'];
        $width = (int) $signature['cta_width'];
        $height = (int) $signature['cta_height'];
        $radius = (int) $signature['cta_radius'];

        $fill = $this->color(
            $image,
            (string) $signature['cta_fill'],
            0.94,
        );
        $circle = $this->color(
            $image,
            (string) $signature['cta_circle_fill'],
            0.98,
        );
        $textColor = $this->color(
            $image,
            (string) $signature['cta_text'],
            1.0,
        );
        $white = $this->color($image, '#FFF9F6', 1.0);

        $this->roundedRectangle(
            $image,
            $x,
            $y,
            $width,
            $height,
            $radius,
            $fill,
        );

        imagefilledellipse(
            $image,
            $x + 70,
            $y + 64,
            94,
            94,
            $circle,
        );

        $plane = [
            $x + 48, $y + 59,
            $x + 91, $y + 45,
            $x + 77, $y + 83,
            $x + 66, $y + 69,
            $x + 59, $y + 79,
        ];
        imagepolygon($image, $plane, $white);
        imagefilledpolygon($image, $plane, $circle);
        imageline(
            $image,
            $x + 49,
            $y + 59,
            $x + 91,
            $y + 45,
            $white,
        );
        imageline(
            $image,
            $x + 91,
            $y + 45,
            $x + 77,
            $y + 83,
            $white,
        );
        imageline(
            $image,
            $x + 49,
            $y + 59,
            $x + 66,
            $y + 69,
            $white,
        );

        $this->drawTextBlock(
            $image,
            $ctaFit['text'],
            $x + 138,
            $y + 79,
            'left',
            self::SANS,
            $ctaFit['font_size'],
            $textColor,
            null,
            $ctaFit['font_size'] + 7,
        );
    }

    /** @param \GdImage|resource $image
     *  @param array<string,mixed> $plan
     *  @param array<string,mixed> $signature
     */
    private function drawPollCard(
        $image,
        array $plan,
        bool $isArmenian,
        array $signature,
    ): void {
        $questionFit = $this->fitOptionalText(
            (string) ($plan['poll_question'] ?? ''),
            self::SERIF_BOLD,
            620,
            2,
            $isArmenian ? 23 : 25,
            17,
        );
        $options = array_values(array_filter(
            is_array($plan['poll_options'] ?? null)
                ? $plan['poll_options']
                : [],
            static fn ($value): bool =>
                is_string($value) && trim($value) !== '',
        ));

        if ($questionFit['text'] === '' || count($options) < 2) {
            return;
        }

        $left = $this->fitOptionalText(
            (string) $options[0],
            self::SANS_BOLD,
            255,
            1,
            22,
            15,
        );
        $right = $this->fitOptionalText(
            (string) $options[1],
            self::SANS_BOLD,
            255,
            1,
            22,
            15,
        );

        $card = $this->color($image, '#FFF8F3', 0.91);
        $leftFill = $this->color($image, '#EAB9BC', 0.92);
        $rightFill = $this->color($image, '#F3E4DE', 0.96);
        $textColor = $this->color($image, '#5A3E46', 1.0);

        $this->roundedRectangle($image, 132, 1205, 760, 255, 34, $card);
        $this->drawTextBlock(
            $image,
            $questionFit['text'],
            512,
            1270,
            'center',
            self::SERIF_BOLD,
            $questionFit['font_size'],
            $textColor,
            null,
            $questionFit['font_size'] + 7,
        );

        $this->roundedRectangle(
            $image,
            170,
            1352,
            315,
            72,
            36,
            $leftFill,
        );
        $this->roundedRectangle(
            $image,
            539,
            1352,
            315,
            72,
            36,
            $rightFill,
        );

        $this->drawTextBlock(
            $image,
            $left['text'],
            327,
            1398,
            'center',
            self::SANS_BOLD,
            $left['font_size'],
            $textColor,
            null,
            $left['font_size'] + 4,
        );
        $this->drawTextBlock(
            $image,
            $right['text'],
            697,
            1398,
            'center',
            self::SANS_BOLD,
            $right['font_size'],
            $textColor,
            null,
            $right['font_size'] + 4,
        );
    }

    /** @param \GdImage|resource $image */
    private function roundedRectangle(
        $image,
        int $x,
        int $y,
        int $width,
        int $height,
        int $radius,
        int $color,
    ): void {
        $radius = max(
            1,
            min($radius, (int) floor(min($width, $height) / 2)),
        );

        imagefilledrectangle(
            $image,
            $x + $radius,
            $y,
            $x + $width - $radius,
            $y + $height,
            $color,
        );
        imagefilledrectangle(
            $image,
            $x,
            $y + $radius,
            $x + $width,
            $y + $height - $radius,
            $color,
        );

        foreach ([
            [$x + $radius, $y + $radius],
            [$x + $width - $radius, $y + $radius],
            [$x + $radius, $y + $height - $radius],
            [$x + $width - $radius, $y + $height - $radius],
        ] as [$cx, $cy]) {
            imagefilledellipse(
                $image,
                $cx,
                $cy,
                $radius * 2,
                $radius * 2,
                $color,
            );
        }
    }

    /** @param \GdImage|resource $image */
    private function drawTextBlock(
        $image,
        string $text,
        int $x,
        int $baselineY,
        string $align,
        string $font,
        int $fontSize,
        int $color,
        ?int $shadowColor,
        int $lineHeight,
    ): void {
        $lines = explode("\n", $text);

        foreach ($lines as $index => $line) {
            if ($line === '') {
                continue;
            }

            $bbox = imagettfbbox($fontSize, 0, $font, $line);
            if (! is_array($bbox)) {
                continue;
            }

            $width = abs((int) $bbox[2] - (int) $bbox[0]);
            $lineX = match ($align) {
                'center' => $x - (int) round($width / 2),
                'right' => $x - $width,
                default => $x,
            };
            $lineY = $baselineY + ($index * $lineHeight);

            if ($shadowColor !== null) {
                imagettftext(
                    $image,
                    $fontSize,
                    0,
                    $lineX + 2,
                    $lineY + 2,
                    $shadowColor,
                    $font,
                    $line,
                );
            }

            imagettftext(
                $image,
                $fontSize,
                0,
                $lineX,
                $lineY,
                $color,
                $font,
                $line,
            );
        }
    }

    /** @param \GdImage|resource $image */
    private function color(
        $image,
        string $hex,
        float $opacity,
    ): int {
        $hex = ltrim($hex, '#');
        if (strlen($hex) !== 6) {
            $hex = '000000';
        }

        $red = hexdec(substr($hex, 0, 2));
        $green = hexdec(substr($hex, 2, 2));
        $blue = hexdec(substr($hex, 4, 2));
        $alpha = (int) round(
            max(0.0, min(1.0, 1.0 - $opacity)) * 127,
        );

        return imagecolorallocatealpha(
            $image,
            $red,
            $green,
            $blue,
            $alpha,
        );
    }

    /** @param \GdImage|resource $image
     *  @return \GdImage|resource
     */
    private function normalizeCanvas($image)
    {
        if (imagesx($image) === 1024 && imagesy($image) === 1824) {
            return $image;
        }

        $canvas = imagecreatetruecolor(1024, 1824);
        if (! $canvas) {
            throw new RuntimeException(
                'Unable to create Story signature canvas.',
            );
        }

        imagecopyresampled(
            $canvas,
            $image,
            0,
            0,
            0,
            0,
            1024,
            1824,
            imagesx($image),
            imagesy($image),
        );

        return $canvas;
    }

    /** @return array{text:string,font_size:int} */
    private function fitRequiredText(
        string $text,
        string $font,
        int $maxPixelWidth,
        int $maxLines,
        int $preferredFontSize,
        int $minimumFontSize,
        string $fallback,
    ): array {
        try {
            return $this->fitTextByPixels(
                $text,
                $font,
                $maxPixelWidth,
                $maxLines,
                $preferredFontSize,
                $minimumFontSize,
            );
        } catch (RuntimeException) {
            return $this->fitTextByPixels(
                $fallback,
                $font,
                $maxPixelWidth,
                $maxLines,
                min($preferredFontSize, 24),
                min($minimumFontSize, 15),
            );
        }
    }

    /** @return array{text:string,font_size:int} */
    private function fitOptionalText(
        string $text,
        string $font,
        int $maxPixelWidth,
        int $maxLines,
        int $preferredFontSize,
        int $minimumFontSize,
    ): array {
        if (trim($text) === '') {
            return ['text' => '', 'font_size' => $preferredFontSize];
        }

        try {
            return $this->fitTextByPixels(
                $text,
                $font,
                $maxPixelWidth,
                $maxLines,
                $preferredFontSize,
                $minimumFontSize,
            );
        } catch (RuntimeException) {
            return ['text' => '', 'font_size' => $minimumFontSize];
        }
    }

    /** @return array{text:string,font_size:int} */
    private function fitTextByPixels(
        string $text,
        string $font,
        int $maxPixelWidth,
        int $maxLines,
        int $preferredFontSize,
        int $minimumFontSize,
    ): array {
        $text = trim(preg_replace('/\\s+/u', ' ', $text) ?? $text);

        if ($text === '') {
            return ['text' => '', 'font_size' => $preferredFontSize];
        }

        for (
            $fontSize = $preferredFontSize;
            $fontSize >= $minimumFontSize;
            $fontSize -= 1
        ) {
            [$wrapped, $overflow] = $this->wrapByPixels(
                $text,
                $font,
                $fontSize,
                $maxPixelWidth,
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
    private function wrapByPixels(
        string $text,
        string $font,
        int $fontSize,
        int $maxPixelWidth,
        int $maxLines,
    ): array {
        $words = preg_split('/\\s+/u', $text) ?: [];
        $lines = [];
        $line = '';

        foreach ($words as $word) {
            if ($this->textWidth($word, $font, $fontSize) > $maxPixelWidth) {
                return ['', true];
            }

            $candidate = $line === '' ? $word : $line.' '.$word;

            if ($this->textWidth(
                $candidate,
                $font,
                $fontSize,
            ) <= $maxPixelWidth) {
                $line = $candidate;
                continue;
            }

            if ($line !== '') {
                $lines[] = $line;
            }
            $line = $word;

            if (count($lines) >= $maxLines) {
                return [implode("\\n", $lines), true];
            }
        }

        if ($line !== '') {
            $lines[] = $line;
        }

        if (count($lines) > $maxLines) {
            return [
                implode("\\n", array_slice($lines, 0, $maxLines)),
                true,
            ];
        }

        return [implode("\\n", $lines), false];
    }

    private function textWidth(
        string $text,
        string $font,
        int $fontSize,
    ): int {
        $bbox = imagettfbbox($fontSize, 0, $font, $text);
        if (! is_array($bbox)) {
            return PHP_INT_MAX;
        }

        return abs((int) $bbox[2] - (int) $bbox[0]);
    }

    private function safeHeadlineFallback(string $language): string
    {
        return match (true) {
            str_starts_with(strtolower($language), 'hy'),
            str_starts_with(strtolower($language), 'am') =>
                'Հատուկ պահերի համար',
            str_starts_with(strtolower($language), 'ru') =>
                'Для особенных моментов',
            str_starts_with(strtolower($language), 'fa') =>
                'برای لحظه‌های خاص',
            default => 'For meaningful moments',
        };
    }

    private function safeCtaFallback(string $language): string
    {
        return match (true) {
            str_starts_with(strtolower($language), 'hy'),
            str_starts_with(strtolower($language), 'am') =>
                'Գրեք մեզ մանրամասների համար',
            str_starts_with(strtolower($language), 'ru') =>
                'Напишите нам для деталей',
            str_starts_with(strtolower($language), 'fa') =>
                'برای جزئیات پیام دهید',
            default => 'Message us for details',
        };
    }

}