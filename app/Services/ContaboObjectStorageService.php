<?php

namespace App\Services;

use App\Services\Storage\StorageTarget;
use App\Services\Storage\StorageTargetRegistry;
use App\Services\Storage\StorageUsageService;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

/**
 * Direct-upload/fetch/URL-generation gateway for ONE Contabo storage target.
 * By default this resolves to the legacy target (contabo_nbx) so existing
 * callers of app(ContaboObjectStorageService::class) keep working unchanged.
 * Call ->forTarget($key) to operate against a different logical target
 * (e.g. contabo_nb_nbx) without touching any other call site.
 */
class ContaboObjectStorageService
{
    private const VIDEO_EXTENSIONS = ['mp4', 'm4v', 'mov', 'mkv', 'webm', 'avi', 'mpeg', 'mpg', 'ts', 'm3u8'];

    private ?string $lastCredentialDiscoveryError = null;

    private StorageTarget $target;

    public function __construct(
        private readonly StorageTargetRegistry $registry,
        private readonly StorageUsageService $usageService,
        private readonly MediaFileValidationService $mediaValidator,
        ?string $targetKey = null,
        private readonly ?ClientInterface $httpClient = null,
    ) {
        $this->target = $this->registry->findOrFail($this->registry->normalizeStoredKey($targetKey));
    }

    public function forTarget(string $targetKey): self
    {
        return new self($this->registry, $this->usageService, $this->mediaValidator, $targetKey, $this->httpClient);
    }

    public function target(): StorageTarget
    {
        return $this->target;
    }

    public function targetKey(): string
    {
        return $this->target->key;
    }

    public function isConfigured(): bool
    {
        if (! $this->target->enabled) {
            return false;
        }

        $this->ensureRuntimeDiskCredentials();

        $disk = config('filesystems.disks.'.$this->diskName(), []);

        return filled($disk['key'] ?? null)
            && filled($disk['secret'] ?? null)
            && filled($disk['bucket'] ?? null)
            && filled($disk['endpoint'] ?? null);
    }

    public function configurationError(): string
    {
        if (! $this->target->enabled) {
            return "Storage target [{$this->target->label}] is disabled in the active .env. Enable it and run php artisan config:clear.";
        }

        $disk = config('filesystems.disks.'.$this->diskName(), []);
        $missing = [];

        if (! filled($disk['bucket'] ?? null)) {
            $missing[] = 'bucket';
        }
        if (! filled($disk['endpoint'] ?? null)) {
            $missing[] = 'endpoint';
        }

        if ($missing !== []) {
            return "Storage target [{$this->target->label}] is missing ".implode(', ', $missing).' configuration in the active .env.';
        }

        if (filled($disk['key'] ?? null) && filled($disk['secret'] ?? null)) {
            return "Storage target [{$this->target->label}] could not initialize the configured S3 disk. Check the access key, secret key, bucket, and endpoint.";
        }

        if ($this->target->key !== $this->registry->legacyKey()) {
            return "Storage target [{$this->target->label}] is missing S3 access credentials in the active .env.";
        }

        $apiConfigured = app(ContaboApiClientService::class)->isConfigured();
        if (! $apiConfigured) {
            return 'Contabo S3 keys are blank and Contabo API credentials are missing in the active .env. Set either CONTABO_OBJECT_STORAGE_ACCESS_KEY/SECRET_KEY or the four CONTABO_API_* credentials.';
        }

        if ($this->lastCredentialDiscoveryError !== null) {
            return 'Contabo API credentials are present, but S3 credential discovery failed: '.$this->lastCredentialDiscoveryError;
        }

        return 'Contabo API credentials are present, but the app could not discover S3 credentials. Check that the API user can access Users and Object Storage credential endpoints.';
    }

    public function diskName(): string
    {
        return $this->target->disk;
    }

    public function bucket(): string
    {
        return $this->target->bucket;
    }

    public function endpoint(): string
    {
        return $this->target->endpoint;
    }

    public function publicBaseUrl(): string
    {
        if ($this->target->publicUrl !== '') {
            return $this->target->publicUrl;
        }

        return $this->endpoint().'/'.$this->bucket();
    }

    public function isContaboPublicUrl(string $url): bool
    {
        return $this->rawObjectKeyFromPublicUrl($url) !== null;
    }

    public function objectKeyFromPublicUrl(string $url): ?string
    {
        $key = $this->rawObjectKeyFromPublicUrl($url);
        if ($key === null || $key === '') {
            return null;
        }

        // Query strings/fragments are deliberately excluded by parse_url().
        // Decode each path segment exactly once so URL-encoded filenames and
        // spaces retain their original S3 key without changing separators.
        $decoded = implode('/', array_map('rawurldecode', explode('/', $key)));

        return $decoded !== '' && ! str_contains($decoded, "\0") ? $decoded : null;
    }

    /**
     * Returns the un-decoded object path when the URL belongs to this exact
     * bucket, or null when it is a different bucket/provider. The empty string
     * is a recognised target root and is converted to null by the public key
     * method above.
     */
    private function rawObjectKeyFromPublicUrl(string $url): ?string
    {
        $urlParts = $this->parsedHttpUrl($url);
        if ($urlParts === null) {
            return null;
        }

        // A configured public/CDN base is authoritative, including custom
        // domains that do not resemble the S3 endpoint at all.
        $publicBase = $this->parsedHttpUrl($this->publicBaseUrl());
        if ($publicBase !== null && $this->sameAuthority($urlParts, $publicBase)) {
            $basePath = rtrim((string) ($publicBase['path'] ?? ''), '/');
            $urlPath = (string) ($urlParts['path'] ?? '');
            if ($basePath === '') {
                return ltrim($urlPath, '/');
            }
            if ($urlPath === $basePath) {
                return '';
            }
            if (str_starts_with($urlPath, $basePath.'/')) {
                return ltrim(substr($urlPath, strlen($basePath)), '/');
            }
        }

        $endpoint = $this->parsedHttpUrl($this->endpoint());
        if ($endpoint === null) {
            return null;
        }

        $urlPath = ltrim((string) ($urlParts['path'] ?? ''), '/');
        if ($this->sameAuthority($urlParts, $endpoint)) {
            $segments = explode('/', $urlPath);
            $first = rawurldecode($segments[0] ?? '');
            $bucket = $this->bucket();
            if ($first === $bucket || str_ends_with($first, ':'.$bucket)) {
                return implode('/', array_slice($segments, 1));
            }
        }

        // Support standard virtual-host S3 addresses while keeping bucket
        // matching exact. A shared Contabo endpoint alone never proves bucket
        // ownership.
        $endpointHost = strtolower((string) ($endpoint['host'] ?? ''));
        $virtualHost = strtolower($this->bucket().'.'.$endpointHost);
        if (strtolower((string) ($urlParts['host'] ?? '')) === $virtualHost
            && $this->samePort($urlParts, $endpoint)) {
            return $urlPath;
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    private function parsedHttpUrl(string $url): ?array
    {
        $parts = parse_url(trim($url));
        if (! is_array($parts)
            || ! in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            || ! is_string($parts['host'] ?? null)
            || $parts['host'] === ''
            || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $parts['host'] = strtolower($parts['host']);
        $parts['path'] = '/'.ltrim((string) ($parts['path'] ?? ''), '/');
        if ($parts['path'] === '/') {
            $parts['path'] = '';
        }

        return $parts;
    }

    /** @param array<string, mixed> $left @param array<string, mixed> $right */
    private function sameAuthority(array $left, array $right): bool
    {
        return strtolower((string) ($left['host'] ?? '')) === strtolower((string) ($right['host'] ?? ''))
            && $this->samePort($left, $right);
    }

    /** @param array<string, mixed> $left @param array<string, mixed> $right */
    private function samePort(array $left, array $right): bool
    {
        $leftPort = $left['port'] ?? (strtolower((string) ($left['scheme'] ?? 'https')) === 'http' ? 80 : 443);
        $rightPort = $right['port'] ?? (strtolower((string) ($right['scheme'] ?? 'https')) === 'http' ? 80 : 443);

        return (int) $leftPort === (int) $rightPort;
    }

    public function publicUrl(string $key): string
    {
        $segments = array_map('rawurlencode', explode('/', ltrim($this->normalizeKey($key), '/')));

        return $this->publicBaseUrl().'/'.implode('/', $segments);
    }

    public function normalizeKey(string $key): string
    {
        $normalized = preg_replace('#/+#', '/', trim($key)) ?: '';

        return ltrim($normalized, '/');
    }

    public function buildObjectKey(
        string $filename,
        string $assetType,
        string $sourceableType,
        int $sourceableId,
        ?string $quality = null,
        ?string $format = null
    ): string {
        $prefix = $this->target->pathPrefix;
        $group = $sourceableType === 'App\Models\Episode' || $assetType === 'episode' ? 'episodes' : 'movies';
        $extension = $this->resolveSafeVideoExtension(
            strtolower((string) pathinfo($filename, PATHINFO_EXTENSION)),
            $format
        );
        $baseName = pathinfo($filename, PATHINFO_FILENAME) ?: 'video';
        $baseName = Str::slug(Str::ascii($baseName));

        if ($baseName === '') {
            $baseName = 'video';
        }

        $qualityPart = $quality && $quality !== 'auto' ? '-'.Str::slug(Str::ascii($quality)) : '';
        $safeName = $baseName.$qualityPart.'-'.now()->format('YmdHis').'-'.Str::lower(Str::random(8)).'.'.$extension;

        return $this->normalizeKey(trim($prefix.'/'.$group.'/'.$sourceableId.'/'.$safeName, '/'));
    }

    /**
     * @return array{ok: bool, key?: string, public_url?: string, file_size?: int|null, inspection?: array<string, mixed>, error?: string|null}
     */
    public function uploadLocalFile(string $absolutePath, string $filename, array $context = []): array
    {
        if (! $this->isConfigured()) {
            return [
                'ok' => false,
                'error' => $this->configurationError(),
            ];
        }

        if (! is_file($absolutePath)) {
            return [
                'ok' => false,
                'error' => 'The source file could not be found before uploading to object storage.',
            ];
        }

        $key = $context['key'] ?? $this->buildObjectKey(
            $filename,
            (string) ($context['asset_type'] ?? 'movie'),
            (string) ($context['sourceable_type'] ?? 'App\Models\Movie'),
            (int) ($context['sourceable_id'] ?? 0),
            isset($context['quality']) ? (string) $context['quality'] : null,
            isset($context['format']) ? (string) $context['format'] : null
        );

        try {
            $inspection = $this->inspectLocalMedia($absolutePath);

            return $this->storeLocalFile($absolutePath, $key, $inspection);
        } catch (\Throwable $exception) {
            return [
                'ok' => false,
                'error' => 'Media upload rejected: '.$exception->getMessage(),
            ];
        }
    }

    /**
     * @return array{ok: bool, key?: string, public_url?: string, file_size?: int|null, inspection?: array<string, mixed>, error?: string|null}
     */
    public function fetchUrlToBucket(
        string $sourceUrl,
        string $sourceableType,
        int $sourceableId,
        string $assetType,
        string $quality = 'auto',
        string $format = 'auto'
    ): array {
        if ($this->isContaboPublicUrl($sourceUrl)) {
            return $this->validateExistingObject($sourceUrl);
        }

        if (! $this->isConfigured()) {
            return [
                'ok' => false,
                'error' => $this->configurationError(),
            ];
        }

        try {
            $client = $this->httpClient ?? new Client([
                'connect_timeout' => (int) config('services.contabo_object_storage.connect_timeout', 30),
                'timeout' => (int) config('services.contabo_object_storage.timeout', 1200),
            ]);

            $response = $client->request('GET', $sourceUrl, [
                'stream' => true,
                'http_errors' => false,
                'decode_content' => false,
            ]);

            $statusCode = $response->getStatusCode();
            if ($statusCode < 200 || $statusCode >= 300) {
                return [
                    'ok' => false,
                    'error' => 'Remote video fetch failed with HTTP '.$statusCode.'.',
                ];
            }

            $validationError = $this->validateRemoteVideoResponse($response, $sourceUrl, $format);
            if ($validationError !== null) {
                return [
                    'ok' => false,
                    'error' => $validationError,
                ];
            }

            $filename = $this->filenameFromUrl(
                $sourceUrl,
                $response->getHeaderLine('Content-Type'),
                $format,
                $response->getHeaderLine('Content-Disposition')
            );
            $key = $this->buildObjectKey($filename, $assetType, $sourceableType, $sourceableId, $quality, $format);
            $temporaryPath = $this->downloadToTemporaryFile($response);

            try {
                $actualBytes = filesize($temporaryPath);
                $expectedHeader = trim($response->getHeaderLine('Content-Length'));
                $expectedBytes = is_numeric($expectedHeader) ? (int) $expectedHeader : null;

                if (! is_int($actualBytes) || $actualBytes <= 0) {
                    throw new RuntimeException('The remote download produced an empty file.');
                }
                $minimumBytes = max(0, (int) config('services.contabo_object_storage.min_fetch_bytes', 262144));
                if ($actualBytes < $minimumBytes) {
                    throw new RuntimeException(
                        "The remote download produced only {$actualBytes} bytes; at least {$minimumBytes} bytes are required."
                    );
                }
                if ($expectedBytes !== null && $expectedBytes !== $actualBytes) {
                    throw new RuntimeException(
                        "The remote download is incomplete: received {$actualBytes} of {$expectedBytes} bytes."
                    );
                }

                $inspection = $this->inspectLocalMedia($temporaryPath);

                return $this->storeLocalFile($temporaryPath, $key, $inspection);
            } finally {
                if (is_file($temporaryPath)) {
                    @unlink($temporaryPath);
                }
            }
        } catch (\Throwable $exception) {
            return [
                'ok' => false,
                'error' => 'Remote video fetch failed: '.$exception->getMessage(),
            ];
        }
    }

    /**
     * @param  array<string, mixed>  $inspection
     * @return array{ok: bool, key?: string, public_url?: string, file_size?: int|null, inspection?: array<string, mixed>, error?: string|null}
     */
    private function storeLocalFile(string $path, string $key, array $inspection): array
    {
        $fileSize = filesize($path);
        if (! is_int($fileSize) || $fileSize <= 0) {
            throw new RuntimeException('The media file disappeared before upload.');
        }

        $stream = fopen($path, 'rb');
        if ($stream === false) {
            throw new RuntimeException('Unable to open the media file for upload.');
        }

        $disk = Storage::disk($this->diskName());
        $stored = false;

        try {
            $options = ['ContentType' => $this->contentTypeForKey($key)];
            if ($this->target->provider !== 'cloudflare_r2') {
                $options['visibility'] = (string) config('services.contabo_object_storage.visibility', 'public');
            }
            $stored = $disk->put($key, $stream, $options);
        } finally {
            fclose($stream);
        }

        if (! $stored) {
            throw new RuntimeException($this->target->label.' upload failed.');
        }

        try {
            $storedBytes = $disk->size($key);
            if ((int) $storedBytes !== $fileSize) {
                throw new RuntimeException(
                    "Uploaded object size mismatch: object storage reports {$storedBytes} bytes; expected {$fileSize}."
                );
            }
        } catch (\Throwable $exception) {
            try {
                $disk->delete($key);
            } catch (\Throwable) {
                // Preserve the original verification error. The exact key is
                // included in storage logs and can be cleaned up manually.
            }

            throw $exception;
        }

        $this->usageService->recordUpload($this->target->key, $fileSize);

        return [
            'ok' => true,
            'key' => $key,
            'public_url' => $this->publicUrl($key),
            'file_size' => $fileSize,
            'inspection' => $inspection,
            'error' => null,
        ];
    }

    private function downloadToTemporaryFile(ResponseInterface $response): string
    {
        $temporaryPath = tempnam(sys_get_temp_dir(), 'narabox-media-');
        if (! is_string($temporaryPath) || $temporaryPath === '') {
            throw new RuntimeException('Unable to allocate a temporary file for the remote video.');
        }

        $output = fopen($temporaryPath, 'wb');
        if ($output === false) {
            @unlink($temporaryPath);
            throw new RuntimeException('Unable to open the temporary media file for writing.');
        }

        $body = $response->getBody();

        try {
            while (! $body->eof()) {
                $chunk = $body->read(1024 * 1024);
                if ($chunk === '') {
                    if ($body->eof()) {
                        break;
                    }

                    throw new RuntimeException('The remote video stream stopped before reaching EOF.');
                }

                $remaining = $chunk;
                while ($remaining !== '') {
                    $written = fwrite($output, $remaining);
                    if ($written === false || $written === 0) {
                        throw new RuntimeException('Writing the remote video to the temporary file failed.');
                    }
                    $remaining = substr($remaining, $written);
                }
            }
        } catch (\Throwable $exception) {
            fclose($output);
            @unlink($temporaryPath);
            throw $exception;
        }

        fclose($output);

        return $temporaryPath;
    }

    /**
     * @return array{ok: bool, key?: string, public_url?: string, file_size?: int|null, inspection?: array<string, mixed>, error?: string|null}
     */
    public function validateExistingObject(string $sourceUrl): array
    {
        if (! $this->isConfigured()) {
            return ['ok' => false, 'error' => $this->configurationError()];
        }

        try {
            $key = $this->objectKeyFromPublicUrl($sourceUrl);
            if ($key === null || ! Storage::disk($this->diskName())->exists($key)) {
                throw new RuntimeException('The referenced object does not exist on the selected storage target.');
            }

            $fileSize = (int) Storage::disk($this->diskName())->size($key);
            $minimumBytes = max(0, (int) config('services.contabo_object_storage.min_fetch_bytes', 262144));
            if ($fileSize < $minimumBytes) {
                throw new RuntimeException("The referenced object is only {$fileSize} bytes and is not a complete video.");
            }

            $inspection = $this->mediaValidationEnabled()
                ? $this->mediaValidator->inspectRemote(
                    $sourceUrl,
                    (bool) config('services.contabo_object_storage.require_playback_compatibility', false),
                )
                : [];
            $probeSize = isset($inspection['probe_size_bytes']) ? (int) $inspection['probe_size_bytes'] : null;
            if ($probeSize !== null && $probeSize > 0 && $probeSize !== $fileSize) {
                throw new RuntimeException(
                    "The public media response reports {$probeSize} bytes, but object storage reports {$fileSize} bytes."
                );
            }

            return [
                'ok' => true,
                'key' => $key,
                'public_url' => $sourceUrl,
                'file_size' => $fileSize,
                'inspection' => $inspection,
                'error' => null,
            ];
        } catch (\Throwable $exception) {
            return [
                'ok' => false,
                'error' => 'Existing media object rejected: '.$exception->getMessage(),
            ];
        }
    }

    /**
     * FFprobe validation is optional so shared-hosting workers can transfer
     * objects without a local media binary. Transfer and stored-size checks
     * remain active regardless of this setting.
     *
     * @return array<string, mixed>
     */
    private function inspectLocalMedia(string $path): array
    {
        if (! $this->mediaValidationEnabled()) {
            return [];
        }

        return $this->mediaValidator->inspectLocal(
            $path,
            (bool) config('services.contabo_object_storage.require_playback_compatibility', false),
        );
    }

    private function mediaValidationEnabled(): bool
    {
        return (bool) config('services.contabo_object_storage.validate_media', false);
    }

    private function contentTypeForKey(string $key): string
    {
        return match (strtolower((string) pathinfo($key, PATHINFO_EXTENSION))) {
            'mp4', 'm4v', 'mov' => 'video/mp4',
            'webm' => 'video/webm',
            'mkv' => 'video/x-matroska',
            'm3u8' => 'application/vnd.apple.mpegurl',
            'ts' => 'video/mp2t',
            default => 'application/octet-stream',
        };
    }

    /**
     * @return array<int, array{key: string, url: string, size?: int|null, last_modified?: mixed}>
     */
    public function listObjects(string $prefix = '', int $limit = 50): array
    {
        $this->ensureRuntimeDiskCredentials();

        $objects = [];
        $files = Storage::disk($this->diskName())->allFiles(trim($prefix, '/'));

        foreach (array_slice($files, 0, max(1, $limit)) as $file) {
            $objects[] = [
                'key' => $file,
                'url' => $this->publicUrl($file),
                'size' => Storage::disk($this->diskName())->size($file),
                'last_modified' => Storage::disk($this->diskName())->lastModified($file),
            ];
        }

        return $objects;
    }

    private function ensureRuntimeDiskCredentials(): void
    {
        $diskName = $this->diskName();
        $disk = config('filesystems.disks.'.$diskName, []);

        if (filled($disk['key'] ?? null) && filled($disk['secret'] ?? null)) {
            return;
        }

        // Contabo API discovery belongs only to the historical primary
        // target. Secondary/managed targets can have different credentials;
        // copying a primary key into them causes confusing failures and can
        // accidentally broaden access between buckets.
        if ($this->target->key !== $this->registry->legacyKey()) {
            return;
        }

        $credentialResult = app(ContaboApiClientService::class)->getS3Credentials();

        if (! ($credentialResult['ok'] ?? false) || ! is_array($credentialResult['data'] ?? null)) {
            $this->lastCredentialDiscoveryError = (string) ($credentialResult['error'] ?? 'No credential details returned by Contabo.');

            return;
        }

        $credentials = $credentialResult['data'];
        $accessKey = (string) ($credentials['accessKey'] ?? '');
        $secretKey = (string) ($credentials['secretKey'] ?? '');

        if ($accessKey === '' || $secretKey === '') {
            $this->lastCredentialDiscoveryError = 'Contabo returned a credential record without accessKey or secretKey.';

            return;
        }

        $this->lastCredentialDiscoveryError = null;

        config([
            'filesystems.disks.'.$diskName.'.key' => $accessKey,
            'filesystems.disks.'.$diskName.'.secret' => $secretKey,
        ]);

        try {
            Storage::forgetDisk($diskName);
        } catch (\Throwable) {
            //
        }
    }

    private function validateRemoteVideoResponse($response, string $sourceUrl, ?string $fallbackFormat = null): ?string
    {
        $contentType = strtolower(trim((string) $response->getHeaderLine('Content-Type')));
        $contentLength = trim((string) $response->getHeaderLine('Content-Length'));
        $contentDisposition = (string) $response->getHeaderLine('Content-Disposition');
        $minBytes = max(0, (int) config('services.contabo_object_storage.min_fetch_bytes', 262144));

        if (is_numeric($contentLength) && (int) $contentLength > 0 && (int) $contentLength < $minBytes) {
            return 'Remote video fetch returned only '.$contentLength.' bytes, which is too small for a playable movie file.';
        }

        if ($this->isHtmlLikeContentType($contentType)) {
            return 'Remote video fetch returned HTML instead of video. The source link may be expired, gated, or a converter landing page.';
        }

        if ($this->isVideoLikeContentType($contentType)) {
            return null;
        }

        if ($this->filenameFromContentDisposition($contentDisposition) !== null) {
            return null;
        }

        $path = (string) (parse_url($sourceUrl, PHP_URL_PATH) ?: '');
        $filename = $this->sanitizeFilename(basename($path));
        if ($filename !== null && $this->hasAllowedVideoExtension($filename)) {
            return null;
        }

        $fallback = strtolower(trim((string) $fallbackFormat));
        if ($fallback !== '' && $fallback !== 'auto' && in_array($fallback, self::VIDEO_EXTENSIONS, true)) {
            return null;
        }

        return 'Remote video fetch did not return a recognizable video response. Content-Type was "'.($contentType ?: 'unknown').'".';
    }

    private function isHtmlLikeContentType(string $contentType): bool
    {
        return str_contains($contentType, 'text/html')
            || str_contains($contentType, 'application/xhtml+xml')
            || str_contains($contentType, 'application/json')
            || str_contains($contentType, 'text/plain');
    }

    private function isVideoLikeContentType(string $contentType): bool
    {
        if ($contentType === '') {
            return false;
        }

        return str_starts_with($contentType, 'video/')
            || str_contains($contentType, 'application/octet-stream')
            || str_contains($contentType, 'binary/octet-stream')
            || str_contains($contentType, 'application/x-download')
            || str_contains($contentType, 'application/force-download')
            || str_contains($contentType, 'application/vnd.apple.mpegurl')
            || str_contains($contentType, 'application/x-mpegurl');
    }

    private function filenameFromUrl(
        string $url,
        ?string $contentType = null,
        ?string $fallbackFormat = null,
        ?string $contentDisposition = null
    ): string {
        $filenameFromDisposition = $this->filenameFromContentDisposition($contentDisposition);
        if ($filenameFromDisposition !== null) {
            return $filenameFromDisposition;
        }

        $extensionFromQuery = $this->extensionFromQueryString($url);
        if ($extensionFromQuery !== null) {
            $basenameFromQuery = $this->basenameFromQueryString($url) ?? ('video-'.now()->format('YmdHis'));
            $baseNameOnly = pathinfo($basenameFromQuery, PATHINFO_FILENAME) ?: $basenameFromQuery;

            return $baseNameOnly.'.'.$extensionFromQuery;
        }

        $path = (string) (parse_url($url, PHP_URL_PATH) ?: '');
        $filename = $this->sanitizeFilename(basename($path));

        if ($filename !== null && $this->hasGenericScriptExtension($filename)) {
            $filename = null;
        }

        if ($filename === null) {
            $query = (string) (parse_url($url, PHP_URL_QUERY) ?: '');
            if ($query !== '') {
                parse_str($query, $params);
                foreach (['file', 'filename', 'name', 'title', 'download', 'url', 'path'] as $key) {
                    $candidate = $this->sanitizeFilename(basename((string) ($params[$key] ?? '')));
                    if ($candidate !== null && $this->hasAllowedVideoExtension($candidate)) {
                        $filename = $candidate;
                        break;
                    }
                }
            }
        }

        if ($filename === null || ! str_contains($filename, '.') || ! $this->hasAllowedVideoExtension($filename)) {
            $extension = $this->resolveSafeVideoExtension(
                $this->extensionFromContentType($contentType),
                $fallbackFormat
            );
            $filename = 'video-'.now()->format('YmdHis').'.'.strtolower($extension);
        }

        return $filename;
    }

    private function filenameFromContentDisposition(?string $contentDisposition): ?string
    {
        if (! is_string($contentDisposition) || trim($contentDisposition) === '') {
            return null;
        }

        if (preg_match("/filename\\*=UTF-8''([^;]+)/i", $contentDisposition, $matches)) {
            $candidate = $this->sanitizeFilename(rawurldecode(trim($matches[1], "\"' ")));
            if ($candidate !== null && $this->hasAllowedVideoExtension($candidate)) {
                return $candidate;
            }
        }

        if (preg_match('/filename="?([^";]+)"?/i', $contentDisposition, $matches)) {
            $candidate = $this->sanitizeFilename(trim($matches[1], "\"' "));
            if ($candidate !== null && $this->hasAllowedVideoExtension($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    private function extensionFromQueryString(string $url): ?string
    {
        $query = (string) (parse_url($url, PHP_URL_QUERY) ?: '');
        if ($query === '') {
            return null;
        }

        parse_str($query, $params);
        foreach (['file', 'filename', 'name', 'title', 'download', 'url', 'path'] as $key) {
            $value = $params[$key] ?? null;
            if (! is_string($value) || trim($value) === '') {
                continue;
            }

            $extension = strtolower((string) pathinfo(basename($value), PATHINFO_EXTENSION));
            if ($extension !== '' && in_array($extension, self::VIDEO_EXTENSIONS, true)) {
                return $extension;
            }
        }

        return null;
    }

    private function basenameFromQueryString(string $url): ?string
    {
        $query = (string) (parse_url($url, PHP_URL_QUERY) ?: '');
        if ($query === '') {
            return null;
        }

        parse_str($query, $params);
        foreach (['file', 'filename', 'name', 'title', 'download', 'url', 'path'] as $key) {
            $candidate = $this->sanitizeFilename(basename((string) ($params[$key] ?? '')));
            if ($candidate !== null && $this->hasAllowedVideoExtension($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    private function sanitizeFilename(?string $filename): ?string
    {
        if (! is_string($filename) || trim($filename) === '') {
            return null;
        }

        $decoded = urldecode($filename);
        $decoded = $this->replaceEmbeddedDomainsWithWhiteLabel($decoded);
        $decoded = preg_replace('/[\s_-]*-[\s_-]*(?=naraboxtv\.com)/i', ' ', $decoded) ?: $decoded;
        $clean = preg_replace('/[^A-Za-z0-9._-]/', '_', $decoded) ?: '';
        $clean = preg_replace('/_+/', '_', $clean) ?: '';
        $clean = ltrim($clean, '.');
        $clean = trim($clean, '_');

        return $clean !== '' ? $clean : null;
    }

    private function replaceEmbeddedDomainsWithWhiteLabel(string $value): string
    {
        return preg_replace(
            '/(?<![A-Za-z0-9])(?:www\.)?(?:[A-Za-z0-9-]+\.)+[A-Za-z]{2,}(?![A-Za-z0-9])/iu',
            'naraboxtv.com',
            $value
        ) ?: $value;
    }

    private function hasGenericScriptExtension(string $filename): bool
    {
        $extension = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));

        return in_array($extension, ['php', 'asp', 'aspx', 'jsp', 'cgi', 'cfm', 'pl', 'py'], true);
    }

    private function hasAllowedVideoExtension(string $filename): bool
    {
        $extension = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));

        return $extension !== '' && in_array($extension, self::VIDEO_EXTENSIONS, true);
    }

    private function resolveSafeVideoExtension(?string $primary, ?string $fallback = null): string
    {
        $primary = strtolower(trim((string) $primary));
        if ($primary !== '' && in_array($primary, self::VIDEO_EXTENSIONS, true)) {
            return $primary;
        }

        $fallback = strtolower(trim((string) $fallback));
        if ($fallback !== '' && $fallback !== 'auto' && in_array($fallback, self::VIDEO_EXTENSIONS, true)) {
            return $fallback;
        }

        return 'mp4';
    }

    private function extensionFromContentType(?string $contentType): ?string
    {
        $normalized = strtolower(trim((string) $contentType));

        return match (true) {
            str_contains($normalized, 'video/mp4') => 'mp4',
            str_contains($normalized, 'video/webm') => 'webm',
            str_contains($normalized, 'video/x-matroska') => 'mkv',
            str_contains($normalized, 'application/vnd.apple.mpegurl') => 'm3u8',
            default => null,
        };
    }
}
