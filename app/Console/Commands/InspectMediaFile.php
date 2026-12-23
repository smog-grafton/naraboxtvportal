<?php

namespace App\Console\Commands;

use App\Services\MediaFileValidationService;
use Illuminate\Console\Command;

class InspectMediaFile extends Command
{
    protected $signature = 'media:inspect
        {target : Absolute local path or HTTP(S) media URL}
        {--allow-incompatible : Report structurally valid media even when it needs NBX transcoding}
        {--json : Print the complete inspection as JSON}';

    protected $description = 'Inspect media structure, codecs, duration, and direct-playback compatibility with FFprobe';

    public function handle(MediaFileValidationService $validator): int
    {
        $target = trim((string) $this->argument('target'));
        $strict = ! (bool) $this->option('allow-incompatible');

        try {
            $inspection = preg_match('~^https?://~i', $target) === 1
                ? $validator->inspectRemote($target, $strict)
                : $validator->inspectLocal($target, $strict);
        } catch (\Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if ((bool) $this->option('json')) {
            $this->line((string) json_encode($inspection, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $video = is_array($inspection['video'] ?? null) ? $inspection['video'] : [];
        $audio = is_array($inspection['audio'] ?? null) ? $inspection['audio'] : [];
        $this->table(['Property', 'Value'], [
            ['Container', $inspection['container'] ?? 'unknown'],
            ['Size', isset($inspection['size_bytes']) ? number_format((int) $inspection['size_bytes']).' bytes' : 'remote'],
            ['Duration', isset($inspection['duration_seconds']) ? $inspection['duration_seconds'].' seconds' : 'unknown'],
            ['Video', implode(' / ', array_filter([$video['codec'] ?? null, $video['codec_tag'] ?? null, $video['profile'] ?? null]))],
            ['Pixel format', $video['pixel_format'] ?? 'unknown'],
            ['Audio', $audio['codec'] ?? 'none'],
            ['Fast start', array_key_exists('fast_start', $inspection) ? ($inspection['fast_start'] ? 'yes' : 'no') : 'not checked remotely'],
            ['Direct playback', ($inspection['playback_compatible'] ?? false) ? 'compatible' : 'requires NBX transcoding'],
        ]);

        return self::SUCCESS;
    }
}
