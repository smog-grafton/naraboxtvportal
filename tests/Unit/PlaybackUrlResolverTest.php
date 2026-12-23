<?php

namespace Tests\Unit;

use App\Services\Media\PlaybackUrlResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PlaybackUrlResolverTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('media.contabo_public_proxy', [
            'enabled' => true,
            'origin_host' => 'usc1.contabostorage.com',
            'public_base_url' => 'https://con-nbx.naraboxtv.com',
        ]);
    }

    #[DataProvider('urls')]
    public function test_resolves_only_the_configured_origin(?string $input, ?string $expected): void
    {
        $resolver = app(PlaybackUrlResolver::class);
        $this->assertSame($expected, $resolver->resolve($input));
        $this->assertSame($expected, $resolver->resolve($expected));
    }

    public static function urls(): array
    {
        $origin = 'https://usc1.contabostorage.com';
        $proxy = 'https://con-nbx.naraboxtv.com';
        $cases = [];
        foreach ([
            '/tenant:nbx/videos/movie.mp4',
            '/tenant:nb-nbx/videos/movie.mp4',
            '/tenant:future-bucket/videos/movie.mp4',
            '/tenant:nbx/movie.mp4?foo=bar&x=1&x=2&X-Amz-Signature=a%2Fb%2Bc+z',
            '/tenant:nbx/My%20Movie%2f%2520%23.mp4?x=%2f#chapter%201',
            '/tenant:nbx/movie.mp4?#',
            '',
            '?token=x#fragment',
            '/5fa286e37e8b403abc5b60ba900a5c3d:nb-nbx/videos/nbx/6320bc8c-697c-4f56-8617-49adbf707abd/faststart/14_naraboxtv_com_play.mp4',
        ] as $suffix) {
            $cases[$suffix ?: 'bare host'] = [$origin.$suffix, $proxy.$suffix];
        }
        foreach ([
            null, '', ' ', '/relative/movie.mp4',
            'https://nbxgen.naraboxtv.com/abc?x=%2F',
            'https://example.com/video.mp4',
            'https://example.com/usc1.contabostorage.com/movie?url=https://usc1.contabostorage.com/abc',
            'https://usc1.contabostorage.com.evil.example/movie.mp4',
            'https://sub.usc1.contabostorage.com/movie.mp4',
            'https://usc1.contabostorage.com@evil.example/movie.mp4',
            'https://user:pass@usc1.contabostorage.com/movie.mp4',
            'ftp://usc1.contabostorage.com/movie.mp4',
            'https://usc1.contabostorage.com:invalid/movie.mp4',
        ] as $index => $url) {
            $cases['unchanged '.$index] = [$url, $url];
        }
        $cases['case insensitive host'] = ['https://USC1.CONTABOSTORAGE.COM/ABC.mp4', $proxy.'/ABC.mp4'];

        return $cases;
    }

    public function test_kill_switch_is_read_on_every_resolution(): void
    {
        $resolver = app(PlaybackUrlResolver::class);
        $url = 'https://usc1.contabostorage.com/tenant:nbx/movie.mp4';
        $this->assertNotSame($url, $resolver->resolve($url));
        config()->set('media.contabo_public_proxy.enabled', false);
        $this->assertSame($url, $resolver->resolve($url));
    }

    public function test_configured_gateway_and_invalid_configuration(): void
    {
        $url = 'https://usc1.contabostorage.com/tenant:nbx/movie.mp4';
        config()->set('media.contabo_public_proxy.public_base_url', 'https://read.example/');
        $this->assertSame('https://read.example/tenant:nbx/movie.mp4', app(PlaybackUrlResolver::class)->resolve($url));
        foreach (['', 'not-a-url', 'https://read.example/bucket', 'https://read.example?token=x'] as $base) {
            config()->set('media.contabo_public_proxy.public_base_url', $base);
            $this->assertSame($url, app(PlaybackUrlResolver::class)->resolve($url));
        }
    }

    public function test_nested_playback_fields_preserve_non_playback_data(): void
    {
        $origin = 'https://usc1.contabostorage.com/tenant:nbx/movie.mp4';
        $public = 'https://con-nbx.naraboxtv.com/tenant:nbx/movie.mp4';
        $r2 = 'https://nbxgen.naraboxtv.com/movie.mp4';
        $input = [
            'url' => $origin,
            'mp4_play_url' => $origin,
            'sources' => [['quality' => '480p', 'url' => $origin], ['quality' => '720p', 'url' => $r2]],
            'qualities' => [['url' => $origin]],
            'locked_qualities' => [['url' => $origin]],
            'bunny_stream' => ['direct_play_url' => $origin],
            'download_url' => $origin,
            'metadata' => ['url' => $origin],
            'subtitles' => [['url' => $origin]],
        ];
        $expected = $input;
        $expected['url'] = $expected['mp4_play_url'] = $public;
        $expected['sources'][0]['url'] = $public;
        $expected['qualities'][0]['url'] = $public;
        $expected['locked_qualities'][0]['url'] = $public;
        $expected['bunny_stream']['direct_play_url'] = $public;
        $this->assertSame($expected, app(PlaybackUrlResolver::class)->resolvePlayback($input));
        $this->assertSame($origin, $input['url']);
        $this->assertNull(app(PlaybackUrlResolver::class)->resolvePlayback(null));
    }
}
