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
        bool $useAiPlacement = true,
        bool $allowPlannerRetry = true,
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
        $aiDesignBackground = ($metadata['ai_design_background'] ?? false) === true;
        $aiStoryDesignPlan = is_array($metadata['ai_story_design_plan'] ?? null)
            ? $metadata['ai_story_design_plan']
            : null;
        $currentPlan = is_array($metadata['overlay_plan'] ?? null)
            ? $metadata['overlay_plan']
            : null;
        $plan = $this->shouldRegeneratePlan($asset)
            ? $this->planner->build(
                $tenant,
                $asset,
                $mode,
                $allowPlannerRetry,
            )
            : ($currentPlan
                ?? $this->existingPlan($asset)
                ?? $this->planner->build(
                    $tenant,
                    $asset,
                    $mode,
                    $allowPlannerRetry,
                ));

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

        $placement = $aiDesignBackground && $aiStoryDesignPlan
            ? []
            : ($useAiPlacement
                ? $this->placementAnalyzer->analyze(
                    $tenant,
                    $asset,
                    $plan,
                )
                : $this->placementAnalyzer->deterministic($asset));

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

            if ($aiDesignBackground && $aiStoryDesignPlan) {
                $this->drawAiStoryDesignPlan(
                    $image,
                    $plan,
                    $aiStoryDesignPlan,
                    (string) ($asset->draft?->language ?? 'en'),
                );
            } elseif ($aiDesignSkeleton) {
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
                        'ai_story_design_plan' => $aiStoryDesignPlan,
                    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ),
                'metadata' => [
                    ...$metadata,
                    'overlay_mode' => $mode,
                    'overlay_rendered' => true,
                    'overlay_renderer' => $aiDesignBackground
                        ? 'gd_ai_design_json_v1'
                        : ($aiDesignSkeleton
                            ? 'gd_ai_design_text_v1'
                            : 'gd_signature_v3'),
                    'overlay_plan' => $plan,
                    'overlay_placement' => $placement,
                    'overlay_placement_mode' =>
                        $useAiPlacement ? 'ai' : 'deterministic',
                    'overlay_planner_retry_allowed' =>
                        $allowPlannerRetry,
                    'story_style_preset' =>
                        ($aiDesignBackground
                            ? ($aiStoryDesignPlan['style_preset'] ?? null)
                            : ($placement['style_preset'] ?? null))
                        ?? ($metadata['story_style_preset']
                            ?? 'premium_editorial_signature'),
                    'text_policy' => 'verified_story_overlay',
                    'final_render_provider' => $aiDesignBackground
                        ? 'openai_background_plus_design_json_plus_gd'
                        : ($aiDesignSkeleton
                            ? 'openai_image_plus_gd_text'
                            : ($metadata['final_render_provider'] ?? 'local_renderer')),
                    'ai_design_text_applied' =>
                        $aiDesignSkeleton || $aiDesignBackground,
                    'ai_design_plan_applied' => $aiDesignBackground,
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
     *  @param array<string,mixed> $design
     */
    private function drawAiStoryDesignPlan(
        $image,
        array $plan,
        array $design,
        string $language,
    ): void {
        $headline = is_array($design['headline'] ?? null)
            ? $design['headline']
            : [];
        $support = is_array($design['support'] ?? null)
            ? $design['support']
            : [];
        $decoration = is_array($design['decoration'] ?? null)
            ? $design['decoration']
            : [];
        $cta = is_array($design['cta'] ?? null)
            ? $design['cta']
            : [];
        $handle = is_array($design['handle'] ?? null)
            ? $design['handle']
            : [];
        $poll = is_array($design['poll'] ?? null)
            ? $design['poll']
            : [];

        $headlineRegion = $this->pixelRegion(
            is_array($headline['region'] ?? null)
                ? $headline['region']
                : [],
            ['x' => 92, 'y' => 145, 'width' => 840, 'height' => 350],
        );
        $headlineFont = $this->designFont(
            (string) ($headline['font'] ?? 'serif_bold'),
        );
        $headlineFit = $this->fitRequiredText(
            (string) ($plan['headline'] ?? ''),
            $headlineFont,
            max(220, $headlineRegion['width']),
            3,
            (int) ($headline['preferred_size'] ?? 48),
            (int) ($headline['minimum_size'] ?? 26),
            $this->safeHeadlineFallback($language),
        );
        $headlineColor = $this->color(
            $image,
            $this->safeHex((string) ($headline['color'] ?? '#8B4E54'), '#8B4E54'),
            1.0,
        );
        $headlineAlign = $this->safeAlign(
            (string) ($headline['align'] ?? 'center'),
        );
        $headlineX = $this->alignedX(
            $headlineRegion,
            $headlineAlign,
        );
        $headlineLines = max(
            1,
            count(explode("\n", $headlineFit['text'])),
        );
        $headlineLineHeight = $headlineFit['font_size'] + 10;
        $headlineBlockHeight = $headlineLines * $headlineLineHeight;
        $headlineY = $headlineRegion['y']
            + max(
                $headlineFit['font_size'],
                (int) round(
                    ($headlineRegion['height'] - $headlineBlockHeight) / 2,
                ) + $headlineFit['font_size'],
            );

        $this->drawTextBlock(
            $image,
            $headlineFit['text'],
            $headlineX,
            $headlineY,
            $headlineAlign,
            $headlineFont,
            $headlineFit['font_size'],
            $headlineColor,
            null,
            $headlineLineHeight,
        );

        if (($support['enabled'] ?? false) === true
            && trim((string) ($plan['subheadline'] ?? '')) !== '') {
            $supportRegion = $this->pixelRegion(
                is_array($support['region'] ?? null)
                    ? $support['region']
                    : [],
                ['x' => 154, 'y' => 520, 'width' => 716, 'height' => 170],
            );
            $supportFont = $this->designFont(
                (string) ($support['font'] ?? 'sans'),
            );
            $supportFit = $this->fitOptionalText(
                (string) ($plan['subheadline'] ?? ''),
                $supportFont,
                max(220, $supportRegion['width']),
                3,
                (int) ($support['preferred_size'] ?? 25),
                (int) ($support['minimum_size'] ?? 15),
            );
            if ($supportFit['text'] !== '') {
                $supportAlign = $this->safeAlign(
                    (string) ($support['align'] ?? 'center'),
                );
                $supportColor = $this->color(
                    $image,
                    $this->safeHex(
                        (string) ($support['color'] ?? '#5A4A4D'),
                        '#5A4A4D',
                    ),
                    1.0,
                );
                $this->drawTextBlock(
                    $image,
                    $supportFit['text'],
                    $this->alignedX($supportRegion, $supportAlign),
                    $supportRegion['y']
                        + (int) round($supportRegion['height'] * 0.45),
                    $supportAlign,
                    $supportFont,
                    $supportFit['font_size'],
                    $supportColor,
                    null,
                    $supportFit['font_size'] + 8,
                );
            }
        }

        if (($decoration['enabled'] ?? false) === true
            && ($decoration['type'] ?? 'none') !== 'none') {
            $this->drawPlannedDecoration(
                $image,
                $decoration,
            );
        }

        if (($poll['enabled'] ?? false) === true
            && ($plan['template'] ?? null) === 'poll_cta') {
            $this->drawPlannedPoll(
                $image,
                $plan,
                $poll,
                $language,
            );
        }

        if (($cta['enabled'] ?? false) === true
            && trim((string) ($plan['cta'] ?? '')) !== '') {
            $this->drawPlannedCta(
                $image,
                (string) $plan['cta'],
                $cta,
                $language,
            );
        }

        if (($handle['enabled'] ?? false) === true
            && trim((string) ($plan['handle'] ?? '')) !== '') {
            $handleRegion = $this->pixelRegion(
                is_array($handle['region'] ?? null)
                    ? $handle['region']
                    : [],
                ['x' => 256, 'y' => 1660, 'width' => 512, 'height' => 82],
            );
            $handleFont = $this->designFont(
                (string) ($handle['font'] ?? 'sans'),
            );
            $handleFit = $this->fitOptionalText(
                (string) $plan['handle'],
                $handleFont,
                max(180, $handleRegion['width']),
                1,
                (int) ($handle['preferred_size'] ?? 19),
                (int) ($handle['minimum_size'] ?? 12),
            );
            if ($handleFit['text'] !== '') {
                $handleAlign = $this->safeAlign(
                    (string) ($handle['align'] ?? 'center'),
                );
                $handleColor = $this->color(
                    $image,
                    $this->safeHex(
                        (string) ($handle['color'] ?? '#5A3E46'),
                        '#5A3E46',
                    ),
                    1.0,
                );
                $this->drawTextBlock(
                    $image,
                    $handleFit['text'],
                    $this->alignedX($handleRegion, $handleAlign),
                    $handleRegion['y']
                        + (int) round($handleRegion['height'] * 0.68),
                    $handleAlign,
                    $handleFont,
                    $handleFit['font_size'],
                    $handleColor,
                    null,
                    $handleFit['font_size'] + 4,
                );
            }
        }
    }

    /** @param \GdImage|resource $image
     *  @param array<string,mixed> $decoration
     */
    private function drawPlannedDecoration(
        $image,
        array $decoration,
    ): void {
        $x = (int) round(
            max(0, min(1000, (int) ($decoration['x'] ?? 200))) * 1.024,
        );
        $y = (int) round(
            max(0, min(1000, (int) ($decoration['y'] ?? 270))) * 1.824,
        );
        $width = (int) round(
            max(0, min(1000, (int) ($decoration['width'] ?? 600))) * 1.024,
        );
        $color = $this->color(
            $image,
            $this->safeHex(
                (string) ($decoration['color'] ?? '#D8A1A0'),
                '#D8A1A0',
            ),
            0.9,
        );

        if ($width < 40) {
            return;
        }

        $type = (string) ($decoration['type'] ?? 'divider');
        if ($type === 'divider_heart') {
            $gap = 70;
            $middle = $x + (int) round($width / 2);
            imageline(
                $image,
                $x,
                $y,
                max($x, $middle - $gap),
                $y,
                $color,
            );
            imageline(
                $image,
                min($x + $width, $middle + $gap),
                $y,
                $x + $width,
                $y,
                $color,
            );
            imagettftext(
                $image,
                34,
                0,
                $middle - 22,
                $y + 16,
                $color,
                self::SANS,
                '♡',
            );

            return;
        }

        imageline(
            $image,
            $x,
            $y,
            $x + $width,
            $y,
            $color,
        );
    }

    /** @param \GdImage|resource $image
     *  @param array<string,mixed> $cta
     */
    private function drawPlannedCta(
        $image,
        string $text,
        array $cta,
        string $language,
    ): void {
        $region = $this->pixelRegion(
            is_array($cta['region'] ?? null)
                ? $cta['region']
                : [],
            ['x' => 184, 'y' => 1486, 'width' => 656, 'height' => 146],
        );
        $radius = (int) round(
            max(0, min(500, (int) ($cta['radius'] ?? 48))) * 1.024,
        );
        $fill = $this->color(
            $image,
            $this->safeHex(
                (string) ($cta['fill_color'] ?? '#DDA9A1'),
                '#DDA9A1',
            ),
            0.96,
        );
        $textColor = $this->color(
            $image,
            $this->safeHex(
                (string) ($cta['text_color'] ?? '#5A3E46'),
                '#5A3E46',
            ),
            1.0,
        );
        $iconFill = $this->color(
            $image,
            $this->safeHex(
                (string) ($cta['icon_fill_color'] ?? '#B96F68'),
                '#B96F68',
            ),
            0.98,
        );
        $iconColor = $this->color(
            $image,
            $this->safeHex(
                (string) ($cta['icon_color'] ?? '#FFF9F6'),
                '#FFF9F6',
            ),
            1.0,
        );

        $this->roundedRectangle(
            $image,
            $region['x'],
            $region['y'],
            $region['width'],
            $region['height'],
            min(
                (int) floor(min($region['width'], $region['height']) / 2),
                max(1, $radius),
            ),
            $fill,
        );

        $icon = (string) ($cta['icon'] ?? 'paper_plane');
        $iconSide = (string) ($cta['icon_side'] ?? 'left');
        $iconDiameter = min(
            max(48, (int) round($region['height'] * 0.72)),
            104,
        );
        $iconCenterY = $region['y']
            + (int) round($region['height'] / 2);
        $iconCenterX = $iconSide === 'right'
            ? $region['x'] + $region['width']
                - (int) round($region['height'] / 2)
            : $region['x'] + (int) round($region['height'] / 2);

        $textLeft = $region['x'] + 34;
        $textRight = $region['x'] + $region['width'] - 34;

        if ($icon !== 'none' && $iconSide !== 'none') {
            imagefilledellipse(
                $image,
                $iconCenterX,
                $iconCenterY,
                $iconDiameter,
                $iconDiameter,
                $iconFill,
            );
            $this->drawPlannedIcon(
                $image,
                $icon,
                $iconCenterX,
                $iconCenterY,
                $iconDiameter,
                $iconColor,
            );

            if ($iconSide === 'left') {
                $textLeft = $iconCenterX
                    + (int) round($iconDiameter / 2)
                    + 24;
            } else {
                $textRight = $iconCenterX
                    - (int) round($iconDiameter / 2)
                    - 24;
            }
        }

        $textWidth = max(160, $textRight - $textLeft);
        $font = $this->designFont(
            (string) ($cta['font'] ?? 'sans'),
        );
        $fit = $this->fitRequiredText(
            $text,
            $font,
            $textWidth,
            2,
            (int) ($cta['preferred_size'] ?? 26),
            (int) ($cta['minimum_size'] ?? 15),
            $this->safeCtaFallback($language),
        );
        $lines = max(1, count(explode("\n", $fit['text'])));
        $lineHeight = $fit['font_size'] + 7;
        $blockHeight = $lines * $lineHeight;
        $baseline = $region['y']
            + (int) round(($region['height'] - $blockHeight) / 2)
            + $fit['font_size'];

        $this->drawTextBlock(
            $image,
            $fit['text'],
            $textLeft + (int) round($textWidth / 2),
            $baseline,
            'center',
            $font,
            $fit['font_size'],
            $textColor,
            null,
            $lineHeight,
        );
    }

    /** @param \GdImage|resource $image */
    private function drawPlannedIcon(
        $image,
        string $icon,
        int $cx,
        int $cy,
        int $diameter,
        int $color,
    ): void {
        $half = max(12, (int) round($diameter * 0.23));

        if ($icon === 'arrow') {
            imageline(
                $image,
                $cx - $half,
                $cy,
                $cx + $half,
                $cy,
                $color,
            );
            imageline(
                $image,
                $cx + $half,
                $cy,
                $cx + (int) round($half * 0.25),
                $cy - (int) round($half * 0.65),
                $color,
            );
            imageline(
                $image,
                $cx + $half,
                $cy,
                $cx + (int) round($half * 0.25),
                $cy + (int) round($half * 0.65),
                $color,
            );

            return;
        }

        $points = [
            $cx - $half, $cy - (int) round($half * 0.2),
            $cx + $half, $cy - $half,
            $cx + (int) round($half * 0.45), $cy + $half,
            $cx, $cy + (int) round($half * 0.25),
            $cx - (int) round($half * 0.35), $cy + (int) round($half * 0.65),
        ];
        imagepolygon($image, $points, $color);
    }

    /** @param \GdImage|resource $image
     *  @param array<string,mixed> $plan
     *  @param array<string,mixed> $poll
     */
    private function drawPlannedPoll(
        $image,
        array $plan,
        array $poll,
        string $language,
    ): void {
        $question = trim((string) ($plan['poll_question'] ?? ''));
        $options = array_values(array_filter(
            is_array($plan['poll_options'] ?? null)
                ? $plan['poll_options']
                : [],
            static fn ($value): bool =>
                is_string($value) && trim($value) !== '',
        ));
        if ($question === '' || count($options) < 2) {
            return;
        }

        $region = $this->pixelRegion(
            is_array($poll['region'] ?? null)
                ? $poll['region']
                : [],
            ['x' => 154, 'y' => 1186, 'width' => 716, 'height' => 274],
        );
        $radius = (int) round(
            max(0, min(500, (int) ($poll['radius'] ?? 28))) * 1.024,
        );
        $fill = $this->color(
            $image,
            $this->safeHex(
                (string) ($poll['fill_color'] ?? '#FFF8F3'),
                '#FFF8F3',
            ),
            0.94,
        );
        $questionColor = $this->color(
            $image,
            $this->safeHex(
                (string) ($poll['question_color'] ?? '#5A3E46'),
                '#5A3E46',
            ),
            1.0,
        );
        $optionText = $this->color(
            $image,
            $this->safeHex(
                (string) ($poll['option_text_color'] ?? '#5A3E46'),
                '#5A3E46',
            ),
            1.0,
        );

        $this->roundedRectangle(
            $image,
            $region['x'],
            $region['y'],
            $region['width'],
            $region['height'],
            min(
                (int) floor(min($region['width'], $region['height']) / 2),
                max(1, $radius),
            ),
            $fill,
        );

        $questionFit = $this->fitOptionalText(
            $question,
            self::SERIF_BOLD,
            max(220, $region['width'] - 80),
            2,
            str_starts_with(strtolower($language), 'hy') ? 22 : 24,
            15,
        );
        $this->drawTextBlock(
            $image,
            $questionFit['text'],
            $region['x'] + (int) round($region['width'] / 2),
            $region['y'] + 64,
            'center',
            self::SERIF_BOLD,
            $questionFit['font_size'],
            $questionColor,
            null,
            $questionFit['font_size'] + 7,
        );

        $gap = 24;
        $optionY = $region['y'] + $region['height'] - 86;
        $optionWidth = (int) floor(
            ($region['width'] - 72 - $gap) / 2,
        );
        foreach ([0, 1] as $index) {
            $optionX = $region['x'] + 36
                + ($index * ($optionWidth + $gap));
            $optionFill = $this->color(
                $image,
                $this->safeHex(
                    (string) (
                        $index === 0
                            ? ($poll['option_fill_left'] ?? '#EAB9BC')
                            : ($poll['option_fill_right'] ?? '#F3E4DE')
                    ),
                    $index === 0 ? '#EAB9BC' : '#F3E4DE',
                ),
                0.96,
            );
            $this->roundedRectangle(
                $image,
                $optionX,
                $optionY,
                $optionWidth,
                58,
                29,
                $optionFill,
            );
            $fit = $this->fitOptionalText(
                (string) $options[$index],
                self::SANS_BOLD,
                max(80, $optionWidth - 30),
                1,
                19,
                12,
            );
            $this->drawTextBlock(
                $image,
                $fit['text'],
                $optionX + (int) round($optionWidth / 2),
                $optionY + 38,
                'center',
                self::SANS_BOLD,
                $fit['font_size'],
                $optionText,
                null,
                $fit['font_size'] + 4,
            );
        }
    }

    /** @param array{x:int,y:int,width:int,height:int} $region */
    private function alignedX(
        array $region,
        string $align,
    ): int {
        return match ($align) {
            'left' => $region['x'],
            'right' => $region['x'] + $region['width'],
            default => $region['x']
                + (int) round($region['width'] / 2),
        };
    }

    private function designFont(string $font): string
    {
        return match ($font) {
            'sans_bold' => self::SANS_BOLD,
            'sans' => self::SANS,
            default => self::SERIF_BOLD,
        };
    }

    private function safeAlign(string $align): string
    {
        return in_array($align, ['left', 'center', 'right'], true)
            ? $align
            : 'center';
    }

    private function safeHex(
        string $value,
        string $fallback,
    ): string {
        return preg_match('/^#[0-9A-Fa-f]{6}$/', $value) === 1
            ? strtoupper($value)
            : strtoupper($fallback);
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
            ?? 'editorial_brand_system'
        );
        $direction = is_array($placement['creative_direction'] ?? null)
            ? $placement['creative_direction']
            : [];
        $layoutFamily = (string) (
            $direction['layout_family']
            ?? ''
        );
        $styleFamily = (string) (
            $direction['style_family']
            ?? ''
        );
        $floral = in_array(
            $style,
            ['floral_brand_system', 'premium_floral_signature'],
            true,
        );
        $leftLayouts = [
            'left_aligned_editorial',
            'asymmetric_right_subject',
            'story_scene_caption',
            'documentary_lower_third',
            'split_editorial',
            'bold_asymmetric',
        ];
        $tone = (string) ($placement['text_tone'] ?? 'dark');
        $anchor = (string) (
            $placement['headline_anchor']
            ?? (in_array($layoutFamily, $leftLayouts, true)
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
            $floral
                ? match ($styleFamily) {
                    'dark_dramatic' => '#B87383',
                    'botanical_natural' => '#9BAE91',
                    'vibrant_modern' => '#DF8997',
                    default => '#D99A9B',
                }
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

        if ($floral
            && in_array(
                $styleFamily,
                ['', 'romantic_pastel', 'luxury_editorial'],
                true,
            )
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
            $handleAlign = (string) ($signature['handle_align'] ?? 'center');
            $handleX = (int) ($signature['handle_x'] ?? 512);
            $this->drawTextBlock(
                $image,
                $handleFit['text'],
                $handleX,
                1752,
                $handleAlign,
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
            ?? 'editorial_brand_system'
        );
        $direction = is_array($placement['creative_direction'] ?? null)
            ? $placement['creative_direction']
            : [];
        $styleFamily = (string) (
            $direction['style_family']
            ?? ''
        );
        $layoutFamily = (string) (
            $direction['layout_family']
            ?? ''
        );
        $floral = in_array(
            $style,
            ['floral_brand_system', 'premium_floral_signature'],
            true,
        );

        $spec = [
            'style' => $style,
            'cta_x' => 132,
            'cta_y' => 1490,
            'cta_width' => 760,
            'cta_height' => 128,
            'cta_radius' => 64,
            'cta_fill' => $floral ? '#F2D4CD' : '#E7DBCF',
            'cta_circle_fill' => $floral ? '#B8756C' : '#9A7E69',
            'cta_text' => '#5A3E46',
            'handle_x' => 512,
            'handle_align' => 'center',
        ];

        if (in_array(
            $layoutFamily,
            [
                'left_aligned_editorial',
                'asymmetric_right_subject',
                'story_scene_caption',
                'split_editorial',
            ],
            true,
        )) {
            $spec['cta_x'] = 72;
            $spec['cta_width'] = 650;
            $spec['handle_x'] = 72;
            $spec['handle_align'] = 'left';
        } elseif ($layoutFamily === 'centered_minimal') {
            $spec['cta_x'] = 212;
            $spec['cta_width'] = 600;
            $spec['cta_height'] = 108;
            $spec['cta_radius'] = 54;
        } elseif ($layoutFamily === 'bold_asymmetric') {
            $spec['cta_x'] = 250;
            $spec['cta_width'] = 690;
            $spec['handle_x'] = 900;
            $spec['handle_align'] = 'right';
        }

        if ($floral) {
            match ($styleFamily) {
                'dark_dramatic' => [
                    $spec['cta_fill'] = '#412D38',
                    $spec['cta_circle_fill'] = '#B96F82',
                    $spec['cta_text'] = '#FFF8F4',
                ],
                'bright_daylight' => [
                    $spec['cta_fill'] = '#F1EAE1',
                    $spec['cta_circle_fill'] = '#91A88B',
                    $spec['cta_text'] = '#475047',
                ],
                'botanical_natural' => [
                    $spec['cta_fill'] = '#DDE5D7',
                    $spec['cta_circle_fill'] = '#819276',
                    $spec['cta_text'] = '#3F4B3C',
                ],
                'minimal_catalog' => [
                    $spec['cta_fill'] = '#EEE8E1',
                    $spec['cta_circle_fill'] = '#9B8778',
                    $spec['cta_text'] = '#403B38',
                ],
                'vibrant_modern' => [
                    $spec['cta_fill'] = '#EBAAB4',
                    $spec['cta_circle_fill'] = '#A95469',
                    $spec['cta_text'] = '#4E2834',
                ],
                default => null,
            };
        }

        return $spec;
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
