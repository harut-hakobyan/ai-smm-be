<?php
declare(strict_types=1);

namespace App\Services\Social;

use App\Models\SocialContentCalendarItem;
use App\Models\SocialVisualAsset;
use App\Models\SocialVisualGenerationRun;
use App\Models\Tenant;
use App\Models\SocialSourceAsset;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

final class GenerateTenantReelAsset
{
    public function __construct(
        private readonly PlanTenantReelAsset $planner,
    ) {}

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
            throw new RuntimeException('Calendar item draft is unavailable for short-form video generation.');
        }

        if ($draft->status !== 'approved'
            || ! in_array($draft->content_type, ['reel', 'story_video'], true)) {
            throw new RuntimeException(
                'Only approved Reel or video Story drafts can produce short-form video assets.',
            );
        }

        $purpose = $draft->content_type === 'story_video'
            ? 'story_video'
            : 'reel';

        $blueprint = $this->planner->plan(
            $tenant,
            $calendarItem,
            $revisionFeedback,
        );

        $source = SocialSourceAsset::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'active')
            ->where('ai_enabled', true)
            ->where('asset_type', 'video')
            ->whereKey((int) $blueprint['source_media_asset_id'])
            ->first();

        if (! $source) {
            throw new RuntimeException('Selected source video is unavailable.');
        }

        $segments = is_array($blueprint['segments'] ?? null)
            ? array_values(array_filter($blueprint['segments'], 'is_array'))
            : [];

        if (count($segments) < 2) {
            throw new RuntimeException('Video blueprint requires at least two segments.');
        }

        $sourcePath = tempnam(sys_get_temp_dir(), 'smm-reel-src-');
        $outputPath = tempnam(sys_get_temp_dir(), 'smm-reel-out-');
        $subtitlePath = null;

        if ($sourcePath === false || $outputPath === false) {
            throw new RuntimeException('Unable to create temporary short-form video files.');
        }

        @unlink($outputPath);
        $outputPath .= '.mp4';

        try {
            $this->copyToLocal($source, $sourcePath);

            $hasAudio = $this->probeHasAudio($sourcePath);
            $targetDuration = max(
                1.0,
                array_sum(array_map(
                    static fn (array $segment): float =>
                        (float) ($segment['duration_seconds'] ?? 0),
                    $segments,
                )),
            );

            $openingText = trim((string) ($blueprint['opening_text'] ?? ''));
            $closingText = trim((string) ($blueprint['closing_text'] ?? ''));

            if ($openingText !== '' || $closingText !== '') {
                $subtitlePath = sys_get_temp_dir().'/smm-reel-'.Str::uuid().'.ass';
                file_put_contents(
                    $subtitlePath,
                    $this->assDocument(
                        $openingText,
                        $closingText,
                        $targetDuration,
                    ),
                );
            }

            $renderedWithText = $subtitlePath !== null
                && $this->render(
                    $sourcePath,
                    $outputPath,
                    $segments,
                    $hasAudio,
                    $subtitlePath,
                );

            if (! $renderedWithText
                && ! $this->render(
                    $sourcePath,
                    $outputPath,
                    $segments,
                    $hasAudio,
                    null,
                )) {
                throw new RuntimeException('FFmpeg could not render the structured short-form video.');
            }

            if (! is_file($outputPath) || filesize($outputPath) < 1024) {
                throw new RuntimeException('Rendered short-form video output is empty.');
            }

            $groupUuid = $supersedes?->asset_group_uuid ?? (string) Str::uuid();
            $version = $supersedes
                ? (int) SocialVisualAsset::query()
                    ->where('tenant_id', $tenant->id)
                    ->where('asset_group_uuid', $groupUuid)
                    ->max('version') + 1
                : 1;

            $path = sprintf(
                'tenants/%d/visuals/%s/v%d.mp4',
                $tenant->id,
                $groupUuid,
                $version,
            );

            $diskName = 'local';
            $disk = Storage::disk($diskName);
            $stream = fopen($outputPath, 'rb');

            if (! is_resource($stream)) {
                throw new RuntimeException('Unable to open rendered short-form video.');
            }

            try {
                if (! $disk->put($path, $stream)) {
                    throw new RuntimeException('Unable to persist rendered short-form video.');
                }
            } finally {
                fclose($stream);
            }

            try {
                $blueprintJson = json_encode(
                    $blueprint,
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
                );

                $visual = SocialVisualAsset::query()->create([
                    'tenant_id' => $tenant->id,
                    'visual_generation_run_id' => $generationRun->id,
                    'calendar_item_id' => $calendarItem->id,
                    'social_content_draft_id' => $draft->id,
                    'asset_group_uuid' => $groupUuid,
                    'supersedes_asset_id' => $supersedes?->id,
                    'version' => $version,
                    'status' => 'generated',
                    'asset_type' => 'video',
                    'purpose' => $purpose,
                    'disk' => $diskName,
                    'path' => $path,
                    'mime_type' => 'video/mp4',
                    'width' => 1080,
                    'height' => 1920,
                    'bytes' => filesize($outputPath),
                    'model' => mb_substr(
                        (string) config(
                            'social.openai.reels.planner_model',
                            config('social.openai.director.model', 'gpt-5.6'),
                        ),
                        0,
                        100,
                    ),
                    'prompt_hash' => hash('sha256', $blueprintJson),
                    'metadata' => [
                        'content_type' => $draft->content_type,
                        'purpose' => $purpose,
                        'builder' => 'ffmpeg_structured_edit',
                        'source_media_asset_id' => $source->id,
                        'source_media_uuid' => $source->uuid,
                        'source_audio_preserved' => $hasAudio,
                        'text_overlay_burned_in' => $renderedWithText,
                        'reel_blueprint' => $blueprint,
                        'revision' => $supersedes !== null,
                        'revision_feedback' => $revisionFeedback,
                        'shadow_mode' => true,
                        'publishing_allowed' => false,
                    ],
                    'generated_at' => now(),
                ]);

                if ($supersedes === null) {
                    SocialSourceAsset::query()
                        ->whereKey($source->id)
                        ->increment('usage_count');

                    $source->forceFill(['last_used_at' => now()])->save();
                }

                return $visual;
            } catch (Throwable $exception) {
                $disk->delete($path);
                throw $exception;
            }
        } finally {
            @unlink($sourcePath);
            @unlink($outputPath);

            if ($subtitlePath !== null) {
                @unlink($subtitlePath);
            }
        }
    }

    private function copyToLocal(
        SocialSourceAsset $asset,
        string $targetPath,
    ): void {
        $stream = Storage::disk($asset->disk)->readStream($asset->path);

        if (! is_resource($stream)) {
            throw new RuntimeException('Unable to read Reel source video.');
        }

        $target = fopen($targetPath, 'wb');

        if (! is_resource($target)) {
            fclose($stream);
            throw new RuntimeException('Unable to create local Reel source.');
        }

        try {
            stream_copy_to_stream($stream, $target);
        } finally {
            fclose($stream);
            fclose($target);
        }
    }

    /** @param list<array<string,mixed>> $segments */
    private function render(
        string $sourcePath,
        string $outputPath,
        array $segments,
        bool $hasAudio,
        ?string $subtitlePath,
    ): bool {
        $filters = [];
        $videoInputs = [];
        $audioInputs = [];

        foreach ($segments as $index => $segment) {
            $start = number_format(
                max(0, (float) ($segment['start_seconds'] ?? 0)),
                3,
                '.',
                '',
            );
            $duration = number_format(
                max(0.75, (float) ($segment['duration_seconds'] ?? 1)),
                3,
                '.',
                '',
            );

            $filters[] = sprintf(
                '[0:v]trim=start=%s:duration=%s,setpts=PTS-STARTPTS,'
                .'scale=1080:1920:force_original_aspect_ratio=decrease,'
                .'pad=1080:1920:(ow-iw)/2:(oh-ih)/2:color=black,'
                .'fps=30,format=yuv420p[v%d]',
                $start,
                $duration,
                $index,
            );
            $videoInputs[] = '[v'.$index.']';

            if ($hasAudio) {
                $filters[] = sprintf(
                    '[0:a]atrim=start=%s:duration=%s,asetpts=PTS-STARTPTS[a%d]',
                    $start,
                    $duration,
                    $index,
                );
                $audioInputs[] = '[a'.$index.']';
            }
        }

        if ($hasAudio) {
            $concat = '';
            foreach ($videoInputs as $index => $videoInput) {
                $concat .= $videoInput.$audioInputs[$index];
            }
            $filters[] = $concat
                .'concat=n='.count($segments).':v=1:a=1[vbase][abase]';
        } else {
            $filters[] = implode('', $videoInputs)
                .'concat=n='.count($segments).':v=1:a=0[vbase]';
        }

        $videoMap = '[vbase]';

        if ($subtitlePath !== null) {
            $safePath = str_replace(
                ['\\', ':', "'"],
                ['\\\\', '\\:', "\\'"],
                $subtitlePath,
            );
            $filters[] = "[vbase]subtitles='{$safePath}'[vout]";
            $videoMap = '[vout]';
        }

        $command = [
            'ffmpeg',
            '-hide_banner',
            '-loglevel', 'error',
            '-i', $sourcePath,
            '-filter_complex', implode(';', $filters),
            '-map', $videoMap,
        ];

        if ($hasAudio) {
            $command = [
                ...$command,
                '-map', '[abase]',
                '-c:a', 'aac',
                '-ar', '48000',
                '-b:a', '128k',
            ];
        } else {
            $command[] = '-an';
        }

        $command = [
            ...$command,
            '-c:v', 'libx264',
            '-preset', 'veryfast',
            '-crf', '22',
            '-pix_fmt', 'yuv420p',
            '-movflags', '+faststart',
            '-y',
            $outputPath,
        ];

        $process = new Process($command);
        $process->setTimeout(240);
        $process->run();

        return $process->isSuccessful()
            && is_file($outputPath)
            && filesize($outputPath) > 1024;
    }

    private function probeHasAudio(string $sourcePath): bool
    {
        $process = new Process([
            'ffprobe',
            '-v', 'error',
            '-select_streams', 'a',
            '-show_entries', 'stream=index',
            '-of', 'csv=p=0',
            $sourcePath,
        ]);
        $process->setTimeout(20);
        $process->run();

        return $process->isSuccessful()
            && trim($process->getOutput()) !== '';
    }

    private function assDocument(
        string $opening,
        string $closing,
        float $duration,
    ): string {
        $opening = $this->assText($opening);
        $closing = $this->assText($closing);

        $openingEnd = min(3.2, max(1.5, $duration * 0.22));
        $closingStart = max(
            $openingEnd + 0.2,
            $duration - min(3.0, max(1.5, $duration * 0.20)),
        );

        $events = [];

        if ($opening !== '') {
            $events[] = sprintf(
                'Dialogue: 0,%s,%s,Main,,0,0,0,,%s',
                $this->assTime(0),
                $this->assTime($openingEnd),
                $opening,
            );
        }

        if ($closing !== '') {
            $events[] = sprintf(
                'Dialogue: 0,%s,%s,Main,,0,0,0,,%s',
                $this->assTime($closingStart),
                $this->assTime($duration),
                $closing,
            );
        }

        return "[Script Info]\n"
            ."ScriptType: v4.00+\n"
            ."PlayResX: 1080\n"
            ."PlayResY: 1920\n"
            ."WrapStyle: 2\n\n"
            ."[V4+ Styles]\n"
            ."Format: Name,Fontname,Fontsize,PrimaryColour,SecondaryColour,OutlineColour,BackColour,Bold,Italic,Underline,StrikeOut,ScaleX,ScaleY,Spacing,Angle,BorderStyle,Outline,Shadow,Alignment,MarginL,MarginR,MarginV,Encoding\n"
            ."Style: Main,DejaVu Sans,64,&H00FFFFFF,&H000000FF,&H00101010,&H66000000,-1,0,0,0,100,100,0,0,1,3,1,2,90,90,170,1\n\n"
            ."[Events]\n"
            ."Format: Layer,Start,End,Style,Name,MarginL,MarginR,MarginV,Effect,Text\n"
            .implode("\n", $events)
            ."\n";
    }

    private function assText(string $text): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        $text = str_replace(
            ['\\', '{', '}'],
            ['\\\\', '\\{', '\\}'],
            $text,
        );

        return Str::limit($text, 90, '');
    }

    private function assTime(float $seconds): string
    {
        $seconds = max(0, $seconds);
        $hours = (int) floor($seconds / 3600);
        $minutes = (int) floor(($seconds % 3600) / 60);
        $whole = (int) floor($seconds % 60);
        $centiseconds = (int) round(
            ($seconds - floor($seconds)) * 100,
        );

        return sprintf(
            '%d:%02d:%02d.%02d',
            $hours,
            $minutes,
            $whole,
            min(99, $centiseconds),
        );
    }
}
