<?php

namespace Tests\Unit;

use App\Services\MediaFileValidationService;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class MediaFileValidationServiceTest extends TestCase
{
    /** @var array<int, string> */
    private array $temporaryFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }

        parent::tearDown();
    }

    public function test_it_accepts_compatible_mp4_and_reports_atom_order(): void
    {
        config(['services.contabo_object_storage.min_fetch_bytes' => 1]);
        $path = $this->createSampleMp4(false);

        $inspection = app(MediaFileValidationService::class)->inspectLocal($path);

        $this->assertTrue($inspection['playback_compatible']);
        $this->assertFalse($inspection['fast_start']);
        $this->assertSame('h264', $inspection['video']['codec']);
        $this->assertSame('avc1', $inspection['video']['codec_tag']);
        $this->assertSame('yuv420p', $inspection['video']['pixel_format']);
        $this->assertSame('aac', $inspection['audio']['codec']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $inspection['sha256']);
        $this->assertContains('moov', array_column($inspection['mp4_atoms'], 'type'));
    }

    public function test_it_rejects_a_truncated_mp4_before_it_can_be_published(): void
    {
        config(['services.contabo_object_storage.min_fetch_bytes' => 1]);
        $source = $this->createSampleMp4(false);
        $truncated = tempnam(sys_get_temp_dir(), 'narabox-truncated-');
        $this->assertIsString($truncated);
        $this->temporaryFiles[] = $truncated;

        $contents = file_get_contents($source);
        $this->assertIsString($contents);
        file_put_contents($truncated, substr($contents, 0, max(64, intdiv(strlen($contents), 2))));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Media validation failed');

        app(MediaFileValidationService::class)->inspectLocal($truncated);
    }

    public function test_it_accepts_a_compatible_video_only_mp4(): void
    {
        config(['services.contabo_object_storage.min_fetch_bytes' => 1]);
        $path = $this->createSampleMp4(true, false);

        $inspection = app(MediaFileValidationService::class)->inspectLocal($path);

        $this->assertTrue($inspection['playback_compatible']);
        $this->assertNull($inspection['audio']);
        $this->assertTrue($inspection['fast_start']);
    }

    public function test_it_flags_mpeg4_part_2_video_for_nbx_transcoding(): void
    {
        config(['services.contabo_object_storage.min_fetch_bytes' => 1]);
        $path = $this->createSampleMp4(true, true, 'mpeg4');
        $validator = app(MediaFileValidationService::class);

        $inspection = $validator->inspectLocal($path, false);
        $this->assertSame('mpeg4', $inspection['video']['codec']);
        $this->assertFalse($inspection['playback_compatible']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Send this source through NBX Engine for transcoding');
        $validator->inspectLocal($path);
    }

    private function createSampleMp4(bool $fastStart, bool $withAudio = true, string $videoCodec = 'libx264'): string
    {
        $ffmpeg = (new ExecutableFinder)->find('ffmpeg');
        if (! is_string($ffmpeg)) {
            $this->markTestSkipped('FFmpeg is required to build the media-validation fixture.');
        }

        $temporaryBase = tempnam(sys_get_temp_dir(), 'narabox-valid-');
        $this->assertIsString($temporaryBase);
        $path = $temporaryBase.'.mp4';
        @unlink($temporaryBase);
        $this->temporaryFiles[] = $path;
        $arguments = [
            $ffmpeg,
            '-y',
            '-nostdin',
            '-hide_banner',
            '-loglevel',
            'error',
            '-f',
            'lavfi',
            '-i',
            'color=c=black:s=64x64:r=10',
        ];
        if ($withAudio) {
            array_push($arguments, '-f', 'lavfi', '-i', 'sine=frequency=1000:sample_rate=44100');
        }
        array_push($arguments, '-t', '1', '-c:v', $videoCodec, '-pix_fmt', 'yuv420p');
        if ($withAudio) {
            array_push($arguments, '-c:a', 'aac');
        }
        if ($fastStart) {
            array_push($arguments, '-movflags', '+faststart');
        }
        $arguments[] = $path;

        $process = new Process($arguments);
        $process->setTimeout(30);
        $process->run();
        if (! $process->isSuccessful()) {
            $this->markTestSkipped('This FFmpeg build cannot create the H.264/AAC test fixture.');
        }

        return $path;
    }
}
