<?php

namespace Tests\Unit;

use App\Services\ContaboObjectStorageService;
use App\Services\ContaboApiClientService;
use App\Services\MediaFileValidationService;
use App\Services\Storage\StorageTargetRegistry;
use App\Services\Storage\StorageUsageService;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Storage;
use ReflectionClass;
use Tests\TestCase;

class ContaboObjectStorageServiceTest extends TestCase
{
    public function test_it_replaces_embedded_domains_in_generated_filenames(): void
    {
        $service = app(ContaboObjectStorageService::class);
        $reflection = new ReflectionClass($service);
        $method = $reflection->getMethod('filenameFromUrl');
        $method->setAccessible(true);

        $filename = $method->invoke(
            $service,
            'https://mobifliks.info/downloadmp4.php?file=luganda/My%20Dearest%20Assassin%20by%20Vj%20Junior%20-%20Mobifliks.com.mp4',
            'video/mp4',
            'mp4'
        );

        $this->assertSame('My_Dearest_Assassin_by_Vj_Junior_naraboxtv.com.mp4', $filename);
        $this->assertStringNotContainsStringIgnoringCase('mobifliks', $filename);
    }

    public function test_it_recognizes_only_its_bucket_across_contabo_url_formats(): void
    {
        config([
            'storage_targets.targets.r2_nbx' => [
                'label' => 'Secondary test target',
                'provider' => 'contabo',
                'disk' => 'r2',
                'endpoint' => 'https://usc1.contabostorage.com',
                'region' => 'US-central',
                'bucket' => 'nb-nbx',
                'public_url' => 'https://usc1.contabostorage.com/tenant-id:nb-nbx',
                'path_prefix' => 'videos',
                'enabled' => true,
                'writable' => true,
                'priority' => 100,
                'capacity_bytes' => 1,
                'reserve_percent' => 0,
                'known_used_bytes' => 0,
                'known_used_at' => null,
            ],
        ]);

        $registry = new StorageTargetRegistry;
        $service = new ContaboObjectStorageService(
            $registry,
            new StorageUsageService($registry),
            app(MediaFileValidationService::class),
            'r2_nbx',
        );

        $tenantPathUrl = 'https://usc1.contabostorage.com/tenant-id:nb-nbx/videos/My%20Movie%20%282026%29.mp4?download=1#ignored';
        $this->assertTrue($service->isContaboPublicUrl($tenantPathUrl));
        $this->assertSame('videos/My Movie (2026).mp4', $service->objectKeyFromPublicUrl($tenantPathUrl));
        $this->assertTrue($service->isContaboPublicUrl('https://usc1.contabostorage.com/nb-nbx/videos/movie.mp4'));
        $this->assertTrue($service->isContaboPublicUrl('https://nb-nbx.usc1.contabostorage.com/videos/movie.mp4'));
        $this->assertFalse($service->isContaboPublicUrl('https://usc1.contabostorage.com/tenant-id:nbx/videos/movie.mp4'));
        $this->assertFalse($service->isContaboPublicUrl('https://usc1.contabostorage.com/other-bucket/videos/movie.mp4'));
    }

    public function test_secondary_target_never_uses_primary_contabo_api_credentials(): void
    {
        config([
            'storage_targets.targets.r2_nbx.enabled' => true,
            'storage_targets.targets.r2_nbx.disk' => 'r2',
            'filesystems.disks.r2.key' => null,
            'filesystems.disks.r2.secret' => null,
        ]);
        $api = \Mockery::mock(ContaboApiClientService::class);
        $api->shouldNotReceive('getS3Credentials');
        $this->app->instance(ContaboApiClientService::class, $api);

        $registry = new StorageTargetRegistry;
        $service = new ContaboObjectStorageService(
            $registry,
            new StorageUsageService($registry),
            app(MediaFileValidationService::class),
            'r2_nbx',
        );

        $this->assertFalse($service->isConfigured());
    }

    public function test_disabled_target_does_not_attempt_runtime_credential_discovery(): void
    {
        config([
            'storage_targets.targets.contabo_nbx.enabled' => false,
            'filesystems.disks.contabo.key' => null,
            'filesystems.disks.contabo.secret' => null,
        ]);
        $api = \Mockery::mock(ContaboApiClientService::class);
        $api->shouldNotReceive('getS3Credentials');
        $this->app->instance(ContaboApiClientService::class, $api);

        $registry = new StorageTargetRegistry;
        $service = new ContaboObjectStorageService(
            $registry,
            new StorageUsageService($registry),
            app(MediaFileValidationService::class),
        );

        $this->assertFalse($service->isConfigured());
    }

    public function test_it_rejects_a_short_remote_body_even_when_the_source_claims_the_full_size(): void
    {
        Storage::fake('r2');
        config([
            'cache.default' => 'array',
            'services.contabo_object_storage.min_fetch_bytes' => 1,
            'services.contabo_object_storage.validate_media' => true,
            'filesystems.disks.r2.key' => 'test-key',
            'filesystems.disks.r2.secret' => 'test-secret',
            'filesystems.disks.r2.bucket' => 'test-bucket',
            'filesystems.disks.r2.endpoint' => 'https://r2.invalid',
            'storage_targets.targets.r2_nbx.enabled' => true,
            'storage_targets.targets.r2_nbx.disk' => 'r2',
            'storage_targets.targets.r2_nbx.bucket' => 'test-bucket',
            'storage_targets.targets.r2_nbx.endpoint' => 'https://r2.invalid',
            'storage_targets.targets.r2_nbx.public_url' => 'https://media.invalid',
        ]);

        $partialBody = str_repeat('x', 138679);
        $client = new Client(['handler' => HandlerStack::create(new MockHandler([
            new Response(200, [
                'Content-Type' => 'video/mp4',
                'Content-Length' => '422701673',
            ], $partialBody),
        ]))]);
        $registry = new StorageTargetRegistry;
        $service = new ContaboObjectStorageService(
            $registry,
            new StorageUsageService($registry),
            app(MediaFileValidationService::class),
            'r2_nbx',
            $client,
        );

        $result = $service->fetchUrlToBucket(
            'https://origin.invalid/movie.mp4',
            'App\\Models\\Movie',
            1860,
            'movie',
            '720p',
            'mp4',
        );

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('received 138679 of 422701673 bytes', $result['error']);
        $this->assertSame([], Storage::disk('r2')->allFiles());
    }

    public function test_it_rejects_a_short_remote_body_when_content_length_is_missing(): void
    {
        Storage::fake('r2');
        config([
            'cache.default' => 'array',
            'services.contabo_object_storage.min_fetch_bytes' => 262144,
            'services.contabo_object_storage.validate_media' => false,
            'filesystems.disks.r2.key' => 'test-key',
            'filesystems.disks.r2.secret' => 'test-secret',
            'filesystems.disks.r2.bucket' => 'test-bucket',
            'filesystems.disks.r2.endpoint' => 'https://r2.invalid',
            'storage_targets.targets.r2_nbx.enabled' => true,
            'storage_targets.targets.r2_nbx.disk' => 'r2',
            'storage_targets.targets.r2_nbx.bucket' => 'test-bucket',
            'storage_targets.targets.r2_nbx.endpoint' => 'https://r2.invalid',
            'storage_targets.targets.r2_nbx.public_url' => 'https://media.invalid',
        ]);

        $client = new Client(['handler' => HandlerStack::create(new MockHandler([
            new Response(200, ['Content-Type' => 'video/mp4'], str_repeat('x', 138688)),
        ]))]);
        $registry = new StorageTargetRegistry;
        $service = new ContaboObjectStorageService(
            $registry,
            new StorageUsageService($registry),
            app(MediaFileValidationService::class),
            'r2_nbx',
            $client,
        );

        $result = $service->fetchUrlToBucket(
            'https://origin.invalid/movie.mp4',
            'App\\Models\\Movie',
            1860,
            'movie',
            '720p',
            'mp4',
        );

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('produced only 138688 bytes', $result['error']);
        $this->assertSame([], Storage::disk('r2')->allFiles());
    }

    public function test_it_publishes_only_after_validating_and_verifying_the_stored_byte_count(): void
    {
        Storage::fake('r2');
        config([
            'cache.default' => 'array',
            'services.contabo_object_storage.min_fetch_bytes' => 1,
            'services.contabo_object_storage.validate_media' => true,
            'filesystems.disks.r2.key' => 'test-key',
            'filesystems.disks.r2.secret' => 'test-secret',
            'filesystems.disks.r2.bucket' => 'test-bucket',
            'filesystems.disks.r2.endpoint' => 'https://r2.invalid',
            'storage_targets.targets.r2_nbx.enabled' => true,
            'storage_targets.targets.r2_nbx.disk' => 'r2',
            'storage_targets.targets.r2_nbx.bucket' => 'test-bucket',
            'storage_targets.targets.r2_nbx.endpoint' => 'https://r2.invalid',
            'storage_targets.targets.r2_nbx.public_url' => 'https://media.invalid',
        ]);

        $completeBody = str_repeat('v', 4096);
        $client = new Client(['handler' => HandlerStack::create(new MockHandler([
            new Response(200, [
                'Content-Type' => 'video/mp4',
                'Content-Length' => (string) strlen($completeBody),
            ], $completeBody),
        ]))]);
        $inspection = [
            'container' => 'mov,mp4,m4a,3gp,3g2,mj2',
            'duration_seconds' => 60.0,
            'video' => ['codec' => 'h264', 'codec_tag' => 'avc1', 'pixel_format' => 'yuv420p'],
            'audio' => ['codec' => 'aac'],
            'playback_compatible' => true,
        ];
        $validator = new class($inspection) extends MediaFileValidationService
        {
            public function __construct(private readonly array $inspection) {}

            public function inspectLocal(string $path, bool $requirePlaybackCompatibility = true): array
            {
                return $this->inspection;
            }
        };
        $registry = new StorageTargetRegistry;
        $service = new ContaboObjectStorageService(
            $registry,
            new StorageUsageService($registry),
            $validator,
            'r2_nbx',
            $client,
        );

        $result = $service->fetchUrlToBucket(
            'https://origin.invalid/movie.mp4',
            'App\\Models\\Movie',
            1860,
            'movie',
            '720p',
            'mp4',
        );

        $this->assertTrue($result['ok']);
        $this->assertSame(strlen($completeBody), $result['file_size']);
        $this->assertSame($inspection, $result['inspection']);
        $this->assertSame($completeBody, Storage::disk('r2')->get($result['key']));
    }

    public function test_it_transfers_and_verifies_media_without_calling_ffprobe_when_validation_is_disabled(): void
    {
        Storage::fake('r2');
        config([
            'cache.default' => 'array',
            'services.contabo_object_storage.min_fetch_bytes' => 1,
            'services.contabo_object_storage.validate_media' => false,
            'services.contabo_object_storage.ffprobe_binary' => '/missing/ffprobe',
            'filesystems.disks.r2.key' => 'test-key',
            'filesystems.disks.r2.secret' => 'test-secret',
            'filesystems.disks.r2.bucket' => 'test-bucket',
            'filesystems.disks.r2.endpoint' => 'https://r2.invalid',
            'storage_targets.targets.r2_nbx.enabled' => true,
            'storage_targets.targets.r2_nbx.disk' => 'r2',
            'storage_targets.targets.r2_nbx.bucket' => 'test-bucket',
            'storage_targets.targets.r2_nbx.endpoint' => 'https://r2.invalid',
            'storage_targets.targets.r2_nbx.public_url' => 'https://media.invalid',
        ]);

        $completeBody = str_repeat('unoptimized-video', 512);
        $client = new Client(['handler' => HandlerStack::create(new MockHandler([
            new Response(200, [
                'Content-Type' => 'video/mp4',
                'Content-Length' => (string) strlen($completeBody),
            ], $completeBody),
        ]))]);
        $validator = new class extends MediaFileValidationService
        {
            public function inspectLocal(string $path, bool $requirePlaybackCompatibility = true): array
            {
                throw new \RuntimeException('FFprobe must not be called.');
            }
        };
        $registry = new StorageTargetRegistry;
        $service = new ContaboObjectStorageService(
            $registry,
            new StorageUsageService($registry),
            $validator,
            'r2_nbx',
            $client,
        );

        $result = $service->fetchUrlToBucket(
            'https://origin.invalid/unoptimized.mp4',
            'App\\Models\\Movie',
            1860,
            'movie',
            '720p',
            'mp4',
        );

        $this->assertTrue($result['ok']);
        $this->assertSame([], $result['inspection']);
        $this->assertSame(strlen($completeBody), $result['file_size']);
        $this->assertSame($completeBody, Storage::disk('r2')->get($result['key']));
    }

    public function test_it_accepts_an_existing_object_without_calling_remote_ffprobe_when_validation_is_disabled(): void
    {
        Storage::fake('r2');
        config([
            'cache.default' => 'array',
            'services.contabo_object_storage.min_fetch_bytes' => 1,
            'services.contabo_object_storage.validate_media' => false,
            'filesystems.disks.r2.key' => 'test-key',
            'filesystems.disks.r2.secret' => 'test-secret',
            'filesystems.disks.r2.bucket' => 'test-bucket',
            'filesystems.disks.r2.endpoint' => 'https://r2.invalid',
            'storage_targets.targets.r2_nbx.enabled' => true,
            'storage_targets.targets.r2_nbx.disk' => 'r2',
            'storage_targets.targets.r2_nbx.bucket' => 'test-bucket',
            'storage_targets.targets.r2_nbx.endpoint' => 'https://r2.invalid',
            'storage_targets.targets.r2_nbx.public_url' => 'https://media.invalid',
        ]);

        Storage::disk('r2')->put('videos/movie.mp4', 'direct-object');
        $validator = new class extends MediaFileValidationService
        {
            public function inspectRemote(string $url, bool $requirePlaybackCompatibility = true): array
            {
                throw new \RuntimeException('Remote FFprobe must not be called.');
            }
        };
        $registry = new StorageTargetRegistry;
        $service = new ContaboObjectStorageService(
            $registry,
            new StorageUsageService($registry),
            $validator,
            'r2_nbx',
        );

        $result = $service->validateExistingObject('https://media.invalid/videos/movie.mp4');

        $this->assertTrue($result['ok']);
        $this->assertSame([], $result['inspection']);
        $this->assertSame(strlen('direct-object'), $result['file_size']);
    }
}
