<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Models\SocialVisualGenerationRun;
use App\Services\Social\GenerateVisualImage;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class GenerateVisualImageTest extends TestCase
{
    public function test_selection_uses_visual_run_provider_and_model(): void
    {
        $service = app(GenerateVisualImage::class);

        $run = new SocialVisualGenerationRun([
            'request' => [
                'image_generation_provider' => 'gemini',
                'image_generation_model' => 'gemini-3.1-flash-image',
            ],
        ]);

        $this->assertSame(
            [
                'provider' => 'gemini',
                'model' => 'gemini-3.1-flash-image',
            ],
            $service->selection($run),
        );
    }

    public function test_gemini_generation_uses_story_aspect_ratio_and_returns_jpeg(): void
    {
        config()->set(
            'social.image_generation.gemini.api_key',
            'test-gemini-key',
        );
        config()->set(
            'social.image_generation.gemini.image_size',
            '1K',
        );

        $jpeg = $this->jpegBytes();

        Http::fake([
            'https://generativelanguage.googleapis.com/*' =>
                Http::response([
                    'candidates' => [[
                        'finishReason' => 'STOP',
                        'content' => [
                            'parts' => [[
                                'inlineData' => [
                                    'mimeType' => 'image/jpeg',
                                    'data' => base64_encode($jpeg),
                                ],
                            ]],
                        ],
                    ]],
                    'usageMetadata' => [
                        'promptTokenCount' => 10,
                    ],
                ], 200),
        ]);

        $result = app(GenerateVisualImage::class)->generate(
            'gemini',
            'gemini-3.1-flash-image',
            'Create a premium bouquet Story.',
            '1024x1824',
            'medium',
            7,
        );

        $this->assertSame('gemini', $result['provider']);
        $this->assertSame(
            'gemini-3.1-flash-image',
            $result['model'],
        );
        $this->assertSame('image/jpeg', $result['mime_type']);
        $this->assertGreaterThan(1024, strlen($result['bytes']));

        Http::assertSent(
            static function ($request): bool {
                $body = $request->data();

                return str_contains(
                    $request->url(),
                    '/v1beta/models/gemini-3.1-flash-image:generateContent',
                )
                    && $request->hasHeader(
                        'x-goog-api-key',
                        'test-gemini-key',
                    )
                    && data_get(
                        $body,
                        'generationConfig.responseModalities.0',
                    ) === 'IMAGE'
                    && data_get(
                        $body,
                        'generationConfig.imageConfig.aspectRatio',
                    ) === '9:16'
                    && data_get(
                        $body,
                        'generationConfig.imageConfig.imageSize',
                    ) === '1K';
            },
        );
    }

    public function test_gemini_reference_image_is_sent_inline(): void
    {
        config()->set(
            'social.image_generation.gemini.api_key',
            'test-gemini-key',
        );

        $jpeg = $this->jpegBytes();

        Http::fake([
            'https://generativelanguage.googleapis.com/*' =>
                Http::response([
                    'candidates' => [[
                        'finishReason' => 'STOP',
                        'content' => [
                            'parts' => [[
                                'inlineData' => [
                                    'mimeType' => 'image/jpeg',
                                    'data' => base64_encode($jpeg),
                                ],
                            ]],
                        ],
                    ]],
                ], 200),
        ]);

        app(GenerateVisualImage::class)->generate(
            'gemini',
            'gemini-3.1-flash-image',
            'Restyle this bouquet.',
            '1024x1824',
            'medium',
            7,
            [[
                'bytes' => $jpeg,
                'mime_type' => 'image/jpeg',
                'filename' => 'bouquet.jpg',
            ]],
        );

        Http::assertSent(
            static function ($request): bool {
                $parts = data_get(
                    $request->data(),
                    'contents.0.parts',
                    [],
                );

                return is_array($parts)
                    && count($parts) === 2
                    && data_get(
                        $parts,
                        '1.inlineData.mimeType',
                    ) === 'image/jpeg'
                    && is_string(
                        data_get($parts, '1.inlineData.data'),
                    );
            },
        );
    }

    private function jpegBytes(): string
    {
        $image = imagecreatetruecolor(256, 256);

        for ($y = 0; $y < 256; $y++) {
            $color = imagecolorallocate(
                $image,
                ($y * 3) % 255,
                ($y * 5) % 255,
                ($y * 7) % 255,
            );
            imageline($image, 0, $y, 255, $y, $color);
        }

        ob_start();
        imagejpeg($image, null, 92);
        $bytes = ob_get_clean();
        imagedestroy($image);

        $this->assertIsString($bytes);

        return $bytes;
    }
}
