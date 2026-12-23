<?php

namespace App\Services;

use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

class MediaFileValidationService
{
    /**
     * Inspect a local media file and reject structurally incomplete media.
     *
     * @return array<string, mixed>
     */
    public function inspectLocal(string $path, bool $requirePlaybackCompatibility = true): array
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException('The media file does not exist or is not readable.');
        }

        $size = filesize($path);
        if (! is_int($size) || $size <= 0) {
            throw new RuntimeException('The media file is empty.');
        }

        $minimumBytes = max(0, (int) config('services.contabo_object_storage.min_fetch_bytes', 262144));
        if ($size < $minimumBytes) {
            throw new RuntimeException("The media file is only {$size} bytes; at least {$minimumBytes} bytes are required.");
        }

        $inspection = $this->probe($path);
        $inspection['size_bytes'] = $size;
        $sha256 = hash_file('sha256', $path);
        if (is_string($sha256)) {
            $inspection['sha256'] = $sha256;
        }

        if ($this->isMp4Container($inspection)) {
            $inspection = array_merge($inspection, $this->inspectMp4Atoms($path, $size));
        }

        $inspection['playback_compatible'] = $this->isBrowserPlaybackCompatible($inspection);

        if ($requirePlaybackCompatibility && ! $inspection['playback_compatible']) {
            throw new RuntimeException($this->compatibilityError($inspection));
        }

        return $inspection;
    }

    /**
     * Inspect a remotely accessible media URL with FFprobe.
     *
     * @return array<string, mixed>
     */
    public function inspectRemote(string $url, bool $requirePlaybackCompatibility = true): array
    {
        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            throw new RuntimeException('The media URL is invalid.');
        }

        $inspection = $this->probe($url);
        $inspection['playback_compatible'] = $this->isBrowserPlaybackCompatible($inspection);

        if ($requirePlaybackCompatibility && ! $inspection['playback_compatible']) {
            throw new RuntimeException($this->compatibilityError($inspection));
        }

        return $inspection;
    }

    /**
     * @return array<string, mixed>
     */
    private function probe(string $input): array
    {
        $ffprobe = $this->ffprobeBinary();
        $process = new Process([
            $ffprobe,
            '-v',
            'error',
            '-show_entries',
            'format=format_name,format_long_name,duration,size,bit_rate:'
                .'stream=index,codec_type,codec_name,codec_long_name,profile,codec_tag_string,pix_fmt,width,height,'
                .'sample_rate,channels,bits_per_raw_sample,level,duration:'
                .'stream_disposition=attached_pic',
            '-of',
            'json',
            $input,
        ]);
        $process->setTimeout(max(10, (int) config('services.contabo_object_storage.ffprobe_timeout', 120)));
        $process->run();

        if (! $process->isSuccessful()) {
            $detail = trim($process->getErrorOutput());
            $detail = $detail !== '' ? preg_replace('/\s+/', ' ', $detail) : 'FFprobe could not parse the file.';

            throw new RuntimeException('Media validation failed: '.mb_substr((string) $detail, 0, 500));
        }

        $data = json_decode($process->getOutput(), true);
        if (! is_array($data)) {
            throw new RuntimeException('Media validation failed because FFprobe returned invalid JSON.');
        }

        $streams = is_array($data['streams'] ?? null) ? $data['streams'] : [];
        $video = collect($streams)->first(function ($stream): bool {
            return is_array($stream)
                && ($stream['codec_type'] ?? null) === 'video'
                && ! (bool) data_get($stream, 'disposition.attached_pic', false);
        });
        $audio = collect($streams)->first(fn ($stream): bool => is_array($stream) && ($stream['codec_type'] ?? null) === 'audio');

        if (! is_array($video)) {
            throw new RuntimeException('Media validation failed: no playable video stream was found.');
        }

        $format = is_array($data['format'] ?? null) ? $data['format'] : [];
        $duration = (float) ($format['duration'] ?? $video['duration'] ?? 0);
        if (! is_finite($duration) || $duration <= 0) {
            throw new RuntimeException('Media validation failed: the video duration is missing or invalid.');
        }

        return [
            'container' => strtolower((string) ($format['format_name'] ?? '')),
            'container_long_name' => (string) ($format['format_long_name'] ?? ''),
            'duration_seconds' => round($duration, 3),
            'bit_rate' => $this->nullableInteger($format['bit_rate'] ?? null),
            'probe_size_bytes' => $this->nullableInteger($format['size'] ?? null),
            'video' => $this->normalizeStream($video),
            'audio' => is_array($audio) ? $this->normalizeStream($audio) : null,
        ];
    }

    private function ffprobeBinary(): string
    {
        $configured = trim((string) config('services.contabo_object_storage.ffprobe_binary', 'ffprobe'));
        if ($configured !== '' && (str_contains($configured, DIRECTORY_SEPARATOR) || is_executable($configured))) {
            if (is_executable($configured)) {
                return $configured;
            }

            throw new RuntimeException("Configured FFprobe binary [{$configured}] is not executable.");
        }

        $resolved = (new ExecutableFinder)->find($configured !== '' ? $configured : 'ffprobe');
        if (! is_string($resolved) || $resolved === '') {
            throw new RuntimeException('FFprobe is required for direct media uploads. Install FFmpeg or set MEDIA_FFPROBE_BINARY.');
        }

        return $resolved;
    }

    /**
     * @param  array<string, mixed>  $stream
     * @return array<string, mixed>
     */
    private function normalizeStream(array $stream): array
    {
        return [
            'codec' => strtolower((string) ($stream['codec_name'] ?? '')),
            'codec_tag' => strtolower((string) ($stream['codec_tag_string'] ?? '')),
            'profile' => (string) ($stream['profile'] ?? ''),
            'pixel_format' => strtolower((string) ($stream['pix_fmt'] ?? '')),
            'bits_per_raw_sample' => $this->nullableInteger($stream['bits_per_raw_sample'] ?? null),
            'level' => $this->nullableInteger($stream['level'] ?? null),
            'width' => $this->nullableInteger($stream['width'] ?? null),
            'height' => $this->nullableInteger($stream['height'] ?? null),
            'sample_rate' => $this->nullableInteger($stream['sample_rate'] ?? null),
            'channels' => $this->nullableInteger($stream['channels'] ?? null),
        ];
    }

    /**
     * @return array{mp4_atoms: array<int, array{type:string,offset:int,size:int}>, fast_start: bool}
     */
    private function inspectMp4Atoms(string $path, int $fileSize): array
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Unable to open the MP4 for structural validation.');
        }

        $atoms = [];
        $offset = 0;

        try {
            while ($offset < $fileSize) {
                if ($fileSize - $offset < 8 || fseek($handle, $offset) !== 0) {
                    throw new RuntimeException("MP4 structure is truncated at byte {$offset}.");
                }

                $header = fread($handle, 8);
                if (! is_string($header) || strlen($header) !== 8) {
                    throw new RuntimeException("MP4 atom header is truncated at byte {$offset}.");
                }

                $sizeParts = unpack('Nsize', substr($header, 0, 4));
                $atomSize = (int) ($sizeParts['size'] ?? 0);
                $type = substr($header, 4, 4);
                $headerSize = 8;

                if ($atomSize === 1) {
                    $extended = fread($handle, 8);
                    if (! is_string($extended) || strlen($extended) !== 8) {
                        throw new RuntimeException("Extended MP4 atom header is truncated at byte {$offset}.");
                    }
                    $parts = unpack('Nhigh/Nlow', $extended);
                    $atomSize = ((int) $parts['high'] * 4294967296) + (int) $parts['low'];
                    $headerSize = 16;
                } elseif ($atomSize === 0) {
                    $atomSize = $fileSize - $offset;
                }

                if ($atomSize < $headerSize) {
                    throw new RuntimeException("MP4 atom [{$type}] has an invalid size at byte {$offset}.");
                }

                $atomEnd = $offset + $atomSize;
                if ($atomEnd > $fileSize) {
                    throw new RuntimeException(
                        "MP4 atom [{$type}] declares {$atomSize} bytes at byte {$offset}, but the file ends at byte {$fileSize}."
                    );
                }

                $atoms[] = [
                    'type' => preg_match('/^[A-Za-z0-9 ]{4}$/', $type) === 1 ? $type : bin2hex($type),
                    'offset' => $offset,
                    'size' => $atomSize,
                ];
                $offset = $atomEnd;
            }
        } finally {
            fclose($handle);
        }

        $types = array_column($atoms, 'type');
        foreach (['ftyp', 'mdat', 'moov'] as $required) {
            if (! in_array($required, $types, true)) {
                throw new RuntimeException("MP4 structure is incomplete: required [{$required}] atom is missing.");
            }
        }

        $moovOffset = (int) $atoms[array_search('moov', $types, true)]['offset'];
        $mdatOffset = (int) $atoms[array_search('mdat', $types, true)]['offset'];

        return [
            'mp4_atoms' => $atoms,
            'fast_start' => $moovOffset < $mdatOffset,
        ];
    }

    /**
     * @param  array<string, mixed>  $inspection
     */
    private function isMp4Container(array $inspection): bool
    {
        $formats = explode(',', (string) ($inspection['container'] ?? ''));

        return count(array_intersect($formats, ['mov', 'mp4', 'm4a', '3gp', '3g2', 'mj2'])) > 0;
    }

    /**
     * @param  array<string, mixed>  $inspection
     */
    private function isBrowserPlaybackCompatible(array $inspection): bool
    {
        if (! $this->isMp4Container($inspection)) {
            return false;
        }

        $video = is_array($inspection['video'] ?? null) ? $inspection['video'] : [];
        $audio = is_array($inspection['audio'] ?? null) ? $inspection['audio'] : null;
        $pixelFormat = strtolower((string) ($video['pixel_format'] ?? ''));
        $bits = $this->nullableInteger($video['bits_per_raw_sample'] ?? null);

        $videoCompatible = strtolower((string) ($video['codec'] ?? '')) === 'h264'
            && in_array(strtolower((string) ($video['codec_tag'] ?? '')), ['', 'avc1'], true)
            && in_array($pixelFormat, ['yuv420p', 'yuvj420p'], true)
            && ($bits === null || $bits <= 8);
        $audioCompatible = $audio === null || strtolower((string) ($audio['codec'] ?? '')) === 'aac';

        return $videoCompatible && $audioCompatible;
    }

    /**
     * @param  array<string, mixed>  $inspection
     */
    private function compatibilityError(array $inspection): string
    {
        $video = is_array($inspection['video'] ?? null) ? $inspection['video'] : [];
        $audio = is_array($inspection['audio'] ?? null) ? $inspection['audio'] : null;

        return sprintf(
            'Media is structurally valid but not in the direct-playback profile (MP4 + H.264 8-bit yuv420p + AAC). Found container=%s, video=%s/%s/%s, audio=%s. Send this source through NBX Engine for transcoding.',
            (string) ($inspection['container'] ?? 'unknown'),
            (string) ($video['codec'] ?? 'none'),
            (string) ($video['codec_tag'] ?? 'none'),
            (string) ($video['pixel_format'] ?? 'none'),
            (string) ($audio['codec'] ?? 'none'),
        );
    }

    private function nullableInteger(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
