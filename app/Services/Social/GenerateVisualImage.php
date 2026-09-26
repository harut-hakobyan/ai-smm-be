<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialVisualGenerationRun;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class GenerateVisualImage
{
    public const PROVIDER_OPENAI = 'openai';
    public const PROVIDER_GEMINI = 'gemini';

    /** @var array<string,list<string>> */
    public const MODELS = [
        self::PROVIDER_OPENAI => [
            'gpt-image-2.5-sunburst',
        ],
        self::PROVIDER_GEMINI => [
            'gemini-3.1-flash-image',
            'gemini-3-pro-image',
            'gemini-3.1-flash-lite-image',
            'gemini-2.5-flash-image',
        ],
    ];

    /**
     * @return array{provider:string,model:string}
     */
    public function selection(
        ?SocialVisualGenerationRun $run = null,
    ): array {
        $request = $run && is_array($run->request)
            ? $run->request
            : [];

        $provider = (string) (
            $request['image_generation_provider']
            ?? config(
                'social.image_generation.default_provider',
                self::PROVIDER_OPENAI,
            )
        );

        $defaultModel = $provider === self::PROVIDER_GEMINI
            ? (string) config(
                'social.image_generation.gemini.default_model',
                'gemini-3.1-flash-image',
            )
            : (string) config(
                'social.openai.visual.image_model',
                'gpt-image-2.5-sunburst',
            );

        $model = (string) (
            $request['image_generation_model']
            ?? $defaultModel
        );

        if (! self::supports($provider, $model)) {
            $provider = self::PROVIDER_OPENAI;
            $model = (string) config(
                'social.openai.visual.image_model',
                'gpt-image-2.5-sunburst',
            );
        }

        return [
            'provider' => $provider,
            'model' => $model,
        ];
    }

    public static function supports(
        string $provider,
        string $model,
    ): bool {
        $models = self::MODELS[$provider] ?? [];

        return in_array($model, $models, true);
    }

    /**
     * @param array<int,array{bytes:string,mime_type:string,filename?:string}> $referenceImages
     * @return array{
     *   bytes:string,
     *   mime_type:string,
     *   provider:string,
     *   model:string,
     *   revised_prompt:?string,
     *   provider_metadata:array<string,mixed>
     * }
     */
    public function generate(
        string $provider,
        string $model,
        string $prompt,
        string $size,
        string $quality,
        int $tenantId,
        array $referenceImages = [],
    ): array {
        if (! self::supports($provider, $model)) {
            throw new RuntimeException(
                'Unsupported image generation provider/model combination.',
            );
        }

        return match ($provider) {
            self::PROVIDER_GEMINI => $this->generateGemini(
                $model,
                $prompt,
                $size,
                $tenantId,
                $referenceImages,
            ),
            default => $this->generateOpenAi(
                $model,
                $prompt,
                $size,
                $quality,
                $tenantId,
                $referenceImages,
            ),
        };
    }

    /**
     * @param array<int,array{bytes:string,mime_type:string,filename?:string}> $referenceImages
     * @return array<string,mixed>
     */
    private function generateOpenAi(
        string $model,
        string $prompt,
        string $size,
        string $quality,
        int $tenantId,
        array $referenceImages,
    ): array {
        $request = Http::withToken($this->openAiApiKey())
            ->acceptJson()
            ->connectTimeout(10)
            ->timeout($referenceImages === [] ? 180 : 300);

        if ($referenceImages === []) {
            $response = $request->post(
                'https://api.openai.com/v1/images/generations',
                [
                    'model' => $model,
                    'prompt' => $prompt,
                    'size' => $size,
                    'quality' => $quality,
                    'background' => 'opaque',
                    'output_format' => 'jpeg',
                    'output_compression' => 92,
                    'user' => 'tenant-'.$tenantId,
                ],
            );
        } else {
            foreach ($referenceImages as $index => $image) {
                $request = $request->attach(
                    'image[]',
                    $image['bytes'],
                    $image['filename']
                        ?? 'reference-'.$index.'.'.
                            $this->extension($image['mime_type']),
                );
            }

            $response = $request->post(
                'https://api.openai.com/v1/images/edits',
                [
                    'model' => $model,
                    'prompt' => $prompt,
                    'size' => $size,
                    'quality' => $quality,
                    'background' => 'opaque',
                    'output_format' => 'jpeg',
                    'output_compression' => 92,
                    'user' => 'tenant-'.$tenantId,
                ],
            );
        }

        if (! $response->successful()) {
            throw new RuntimeException(
                $this->failure(
                    'OpenAI image generation failed',
                    $response,
                ),
            );
        }

        $encoded = $response->json('data.0.b64_json');
        if (! is_string($encoded) || $encoded === '') {
            throw new RuntimeException(
                'OpenAI image generation returned no image bytes.',
            );
        }

        $bytes = base64_decode($encoded, true);
        if (! is_string($bytes) || strlen($bytes) < 1024) {
            throw new RuntimeException(
                'OpenAI image generation returned invalid image bytes.',
            );
        }

        return [
            'bytes' => $this->normalizeJpeg($bytes),
            'mime_type' => 'image/jpeg',
            'provider' => self::PROVIDER_OPENAI,
            'model' => $model,
            'revised_prompt' => is_string(
                $response->json('data.0.revised_prompt'),
            )
                ? (string) $response->json('data.0.revised_prompt')
                : null,
            'provider_metadata' => [],
        ];
    }

    /**
     * @param array<int,array{bytes:string,mime_type:string,filename?:string}> $referenceImages
     * @return array<string,mixed>
     */
    private function generateGemini(
        string $model,
        string $prompt,
        string $size,
        int $tenantId,
        array $referenceImages,
    ): array {
        $parts = [
            ['text' => $prompt],
        ];

        foreach ($referenceImages as $image) {
            $parts[] = [
                'inlineData' => [
                    'mimeType' => $image['mime_type'],
                    'data' => base64_encode($image['bytes']),
                ],
            ];
        }

        $response = Http::withHeaders([
            'x-goog-api-key' => $this->geminiApiKey(),
        ])
            ->acceptJson()
            ->connectTimeout(10)
            ->timeout(300)
            ->post(
                'https://generativelanguage.googleapis.com/v1beta/models/'.
                    rawurlencode($model).
                    ':generateContent',
                [
                    'contents' => [[
                        'role' => 'user',
                        'parts' => $parts,
                    ]],
                    'generationConfig' => [
                        'responseModalities' => ['IMAGE'],
                        'imageConfig' => [
                            'aspectRatio' => $this->aspectRatio($size),
                            'imageSize' => $this->geminiImageSize($model),
                        ],
                    ],
                ],
            );

        if (! $response->successful()) {
            throw new RuntimeException(
                $this->failure(
                    'Google AI Studio image generation failed',
                    $response,
                ),
            );
        }

        $parts = $response->json('candidates.0.content.parts', []);
        if (! is_array($parts)) {
            throw new RuntimeException(
                'Google AI Studio image generation returned no image parts.',
            );
        }

        $encoded = null;
        $mimeType = null;

        foreach ($parts as $part) {
            if (! is_array($part)) {
                continue;
            }

            $inline = $part['inlineData']
                ?? $part['inline_data']
                ?? null;

            if (! is_array($inline)) {
                continue;
            }

            $candidate = $inline['data'] ?? null;
            if (is_string($candidate) && $candidate !== '') {
                $encoded = $candidate;
                $mimeType = (string) (
                    $inline['mimeType']
                    ?? $inline['mime_type']
                    ?? 'image/png'
                );
                break;
            }
        }

        if (! is_string($encoded) || $encoded === '') {
            throw new RuntimeException(
                'Google AI Studio image generation returned no image bytes.',
            );
        }

        $bytes = base64_decode($encoded, true);
        if (! is_string($bytes) || strlen($bytes) < 1024) {
            throw new RuntimeException(
                'Google AI Studio image generation returned invalid image bytes.',
            );
        }

        return [
            'bytes' => $this->normalizeJpeg($bytes),
            'mime_type' => 'image/jpeg',
            'provider' => self::PROVIDER_GEMINI,
            'model' => $model,
            'revised_prompt' => null,
            'provider_metadata' => [
                'source_mime_type' => $mimeType,
                'finish_reason' =>
                    $response->json('candidates.0.finishReason'),
                'usage_metadata' =>
                    $response->json('usageMetadata', []),
                'tenant_reference' => 'tenant-'.$tenantId,
            ],
        ];
    }

    private function normalizeJpeg(string $bytes): string
    {
        $info = @getimagesizefromstring($bytes);
        if (! is_array($info)
            || ($info[0] ?? 0) < 1
            || ($info[1] ?? 0) < 1) {
            throw new RuntimeException(
                'Generated image is unreadable.',
            );
        }

        if (($info['mime'] ?? null) === 'image/jpeg') {
            return $bytes;
        }

        if (! extension_loaded('gd')) {
            throw new RuntimeException(
                'GD is required to normalize generated images.',
            );
        }

        $image = @imagecreatefromstring($bytes);
        if (! $image) {
            throw new RuntimeException(
                'Unable to decode generated image.',
            );
        }

        try {
            ob_start();
            $saved = imagejpeg($image, null, 92);
            $jpeg = ob_get_clean();

            if (! $saved
                || ! is_string($jpeg)
                || strlen($jpeg) < 1024) {
                throw new RuntimeException(
                    'Unable to encode generated image as JPEG.',
                );
            }

            return $jpeg;
        } finally {
            if ($image instanceof \GdImage || is_resource($image)) {
                imagedestroy($image);
            }
        }
    }

    private function aspectRatio(string $size): string
    {
        return match ($size) {
            '1024x1824' => '9:16',
            '1024x1280' => '4:5',
            default => '1:1',
        };
    }

    private function geminiImageSize(string $model): string
    {
        if ($model === 'gemini-3.1-flash-lite-image'
            || $model === 'gemini-2.5-flash-image') {
            return '1K';
        }

        return (string) config(
            'social.image_generation.gemini.image_size',
            '1K',
        );
    }

    private function openAiApiKey(): string
    {
        $key = config('social.openai.api_key');

        if (! is_string($key) || trim($key) === '') {
            throw new RuntimeException(
                'OpenAI API key is not configured.',
            );
        }

        return $key;
    }

    private function geminiApiKey(): string
    {
        $key = config('social.image_generation.gemini.api_key');

        if (! is_string($key) || trim($key) === '') {
            throw new RuntimeException(
                'Google AI Studio API key is not configured.',
            );
        }

        return $key;
    }

    private function extension(string $mimeType): string
    {
        return match ($mimeType) {
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => 'jpg',
        };
    }

    private function failure(
        string $prefix,
        Response $response,
    ): string {
        $message = $response->json('error.message');

        return $prefix.' (HTTP '.$response->status().')'
            .(is_string($message) && $message !== ''
                ? ': '.mb_substr($message, 0, 900)
                : '.');
    }
}
