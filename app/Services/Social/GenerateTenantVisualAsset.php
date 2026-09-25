<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialContentCalendarItem;
use App\Models\SocialVisualAsset;
use App\Models\SocialVisualGenerationRun;
use App\Models\Tenant;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

final class GenerateTenantVisualAsset
{
    public function generate(
        Tenant $tenant,
        SocialContentCalendarItem $calendarItem,
        SocialVisualGenerationRun $generationRun,
        ?SocialVisualAsset $supersedes = null,
        array $revisionFeedback = [],
    ): SocialVisualAsset {
        $calendarItem->loadMissing('draft');

        $draft = $calendarItem->draft;
        if (! $draft || $draft->tenant_id !== $tenant->id) {
            throw new RuntimeException('Calendar item draft is unavailable for visual generation.');
        }

        if ($draft->status !== 'approved') {
            throw new RuntimeException('Only Critic-approved drafts can produce visual assets.');
        }

        $model = (string) config('social.openai.visual.image_model', 'gpt-image-2.5-sunburst');
        $quality = (string) config('social.openai.visual.quality', 'medium');
        $size = $draft->content_type === 'reel' ? '1024x1824' : '1024x1280';
        $purpose = match ($draft->content_type) {
            'carousel' => 'carousel_cover',
            'reel' => 'reel_cover',
            default => 'post_image',
        };

        $source = is_array($draft->source_snapshot) ? $draft->source_snapshot : [];
        $businessFacts = is_array($source['business_facts'] ?? null)
            ? $source['business_facts']
            : [];

        $prompt = $this->prompt(
            $draft->content_type,
            $draft->visual_brief,
            $draft->angle,
            $draft->target_audience,
            $businessFacts,
            $revisionFeedback,
        );

        $response = Http::withToken($this->apiKey())
            ->acceptJson()
            ->connectTimeout(10)
            ->timeout(180)
            ->post('https://api.openai.com/v1/images/generations', [
                'model' => $model,
                'prompt' => $prompt,
                'size' => $size,
                'quality' => $quality,
                'background' => 'opaque',
                'output_format' => 'jpeg',
                'output_compression' => 90,
                'user' => 'tenant-'.$tenant->id,
            ]);

        if (! $response->successful()) {
            throw new RuntimeException($this->failure(
                'Visual Creator image generation failed',
                $response,
            ));
        }

        $encoded = $response->json('data.0.b64_json');
        if (! is_string($encoded) || $encoded === '') {
            throw new RuntimeException('Visual Creator returned no image bytes.');
        }

        $bytes = base64_decode($encoded, true);
        if (! is_string($bytes) || strlen($bytes) < 1024) {
            throw new RuntimeException('Visual Creator returned invalid image bytes.');
        }

        $imageInfo = @getimagesizefromstring($bytes);
        if (! is_array($imageInfo) || ($imageInfo[0] ?? 0) < 1 || ($imageInfo[1] ?? 0) < 1) {
            throw new RuntimeException('Visual Creator returned an unreadable image.');
        }

        $groupUuid = $supersedes?->asset_group_uuid ?? (string) Str::uuid();
        $version = $supersedes
            ? (int) SocialVisualAsset::query()
                ->where('tenant_id', $tenant->id)
                ->where('asset_group_uuid', $groupUuid)
                ->max('version') + 1
            : 1;

        $path = sprintf(
            'tenants/%d/visuals/%s/v%d.jpg',
            $tenant->id,
            $groupUuid,
            $version,
        );

        $disk = Storage::disk('local');
        if (! $disk->put($path, $bytes)) {
            throw new RuntimeException('Unable to persist generated visual asset.');
        }

        try {
            return SocialVisualAsset::query()->create([
                'tenant_id' => $tenant->id,
                'visual_generation_run_id' => $generationRun->id,
                'calendar_item_id' => $calendarItem->id,
                'social_content_draft_id' => $draft->id,
                'asset_group_uuid' => $groupUuid,
                'supersedes_asset_id' => $supersedes?->id,
                'version' => $version,
                'status' => 'generated',
                'asset_type' => 'image',
                'purpose' => $purpose,
                'disk' => 'local',
                'path' => $path,
                'mime_type' => 'image/jpeg',
                'width' => (int) $imageInfo[0],
                'height' => (int) $imageInfo[1],
                'bytes' => strlen($bytes),
                'model' => mb_substr($model, 0, 100),
                'prompt_hash' => hash('sha256', $prompt),
                'metadata' => [
                    'quality' => $quality,
                    'requested_size' => $size,
                    'content_type' => $draft->content_type,
                    'purpose' => $purpose,
                    'revision' => $supersedes !== null,
                    'revision_feedback' => $revisionFeedback,
                    'revised_prompt' => $response->json('data.0.revised_prompt'),
                    'visual_brief' => $draft->visual_brief,
                    'shadow_mode' => true,
                    'text_policy' => 'textless_base_image',
                    'publishing_allowed' => false,
                ],
                'generated_at' => now(),
            ]);
        } catch (\Throwable $exception) {
            $disk->delete($path);
            throw $exception;
        }
    }

    /** @param array<string,mixed> $businessFacts */
    private function prompt(
        string $contentType,
        ?string $visualBrief,
        ?string $angle,
        ?string $targetAudience,
        array $businessFacts,
        array $revisionFeedback,
    ): string {
        $businessName = trim((string) ($businessFacts['business_name'] ?? ''));
        $industry = trim((string) ($businessFacts['industry'] ?? ''));
        $description = trim((string) ($businessFacts['description'] ?? ''));
        $city = trim((string) ($businessFacts['city'] ?? ''));

        $facts = array_filter([
            $businessName !== '' ? 'Business: '.$businessName : null,
            $industry !== '' ? 'Industry: '.$industry : null,
            $description !== '' ? 'Business description: '.mb_substr($description, 0, 1000) : null,
            $city !== '' ? 'City: '.$city : null,
        ]);

        $feedback = '';
        if ($revisionFeedback !== []) {
            $feedback = "\nRevision feedback from visual QC: ".
                json_encode(
                    $revisionFeedback,
                    JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
                );
        }

        return implode("\n", [
            'Create a polished organic Instagram marketing visual for a real business.',
            'This is a draft creative asset, not proof that any depicted product, place, person, event, or scene exists.',
            'Use only the factual business context below as authority. The visual brief and angle are creative direction, not factual evidence.',
            ...$facts,
            'Requested Instagram content type: '.$contentType,
            'Creative angle: '.mb_substr(trim((string) $angle), 0, 800),
            'Target audience: '.mb_substr(trim((string) $targetAudience), 0, 500),
            'Visual brief: '.mb_substr(trim((string) $visualBrief), 0, 1400),
            'Style: premium, realistic, editorial social-media photography; natural light; believable materials and proportions; modern composition.',
            'Do not render any visible words, captions, logos, watermarks, QR codes, UI, price tags, signs created for the image, or brand marks.',
            'If the visual brief describes a headline, checklist, labels, questions, branded card, or other typography, translate that request into a polished TEXT-FREE base composition using layout, empty safe areas, icons, panels, dividers, or other non-text visual structure.',
            'Do not imitate copy with fake words, gibberish, placeholder text bars, pseudo-letters, or fabricated branding.',
            'Do not fabricate recognizable landmarks, products, uniforms, awards, testimonials, celebrities, or official affiliations.',
            'If the brief is too specific for the supported facts, make the scene more generic rather than inventing facts.',
            'Leave comfortable visual breathing room for a later verified text-overlay stage, but generate the base image itself without text.',
            $feedback,
        ]);
    }

    private function apiKey(): string
    {
        $key = config('social.openai.api_key');
        if (! is_string($key) || trim($key) === '') {
            throw new RuntimeException('OpenAI API key is not configured for Visual Creator.');
        }

        return $key;
    }

    private function failure(string $prefix, Response $response): string
    {
        $details = array_values(array_filter([
            $response->json('error.code'),
            $response->json('error.type'),
            is_string($response->json('error.message'))
                ? mb_substr((string) $response->json('error.message'), 0, 500)
                : null,
        ], static fn ($value): bool => is_string($value) && $value !== ''));

        return $prefix.' (HTTP '.$response->status()
            .($details !== [] ? ' / '.implode(' / ', $details) : '')
            .').';
    }
}
