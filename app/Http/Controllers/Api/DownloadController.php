<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DownloadSource;
use App\Services\ContaboObjectStorageService;
use App\Services\MediaAccessService;
use App\Services\Storage\StorageTargetRegistry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/**
 * @group Player & Downloads
 *
 * Laravel authorizes downloads and issues a provider URL. It never transfers
 * remote media bytes through the primary PHP-FPM pool.
 */
class DownloadController extends Controller
{
    public function __construct(
        private readonly MediaAccessService $mediaAccess,
        private readonly ContaboObjectStorageService $contaboStorage,
        private readonly StorageTargetRegistry $storageTargets,
    ) {}

    private function restrictedPayload(): array
    {
        return [
            'code' => 'CONTENT_RESTRICTED',
            'status' => 'dmca_removed',
            'title' => 'Content unavailable',
            'message' => 'This title has been restricted following a copyright or compliance request received by NaraboxTV. We take intellectual property and platform safety seriously and review all reports in accordance with our compliance process.',
            'actions' => ['copyright_policy', 'contact_support'],
        ];
    }

    /**
     * Exchange an authenticated request for a temporary object-storage URL.
     * The response has the historical metadata fields, but download_url now
     * points to the delivery system rather than a PHP streaming endpoint.
     */
    public function authorizeDownload(Request $request, $id)
    {
        $downloadSource = DownloadSource::findOrFail($id);
        $downloadable = $this->validatedDownloadable($downloadSource);
        if ($downloadable instanceof \Illuminate\Http\JsonResponse) {
            return $downloadable;
        }

        $user = Auth::guard('sanctum')->user();
        $denial = $this->accessDenial($downloadable, $user);
        if ($denial !== null) {
            return response()->json($denial['body'], $denial['status']);
        }

        $expiresAt = now()->addHours(24);
        $downloadUrl = $this->temporaryObjectStorageUrl($downloadSource, $expiresAt);

        // A Laravel signed link is retained solely for explicitly configured
        // Nginx X-Accel-Redirect delivery of old local files. It can never
        // become a remote-download PHP proxy.
        if ($downloadUrl === null && $this->canUseLocalAccelDelivery($downloadSource)) {
            $downloadUrl = URL::temporarySignedRoute(
                'downloads.file',
                $expiresAt,
                ['id' => $downloadSource->id]
            );
        }

        if ($downloadUrl === null) {
            return $this->deliveryUnavailable($downloadSource);
        }

        return response()->json([
            'download_url' => $downloadUrl,
            'expires_at' => $expiresAt->toIso8601String(),
            'label' => $downloadSource->label,
            'format' => $downloadSource->format,
            'file_size' => $downloadSource->file_size,
        ])->header('Cache-Control', 'no-store, private');
    }

    /**
     * Legacy direct endpoint. Authentication/entitlement still happens here;
     * on success the request is redirected to a provider URL or handed to
     * Nginx via X-Accel-Redirect. No movie bytes are emitted by PHP.
     */
    public function download(Request $request, $id)
    {
        $downloadSource = DownloadSource::findOrFail($id);
        $downloadable = $this->validatedDownloadable($downloadSource);
        if ($downloadable instanceof \Illuminate\Http\JsonResponse) {
            return $downloadable;
        }

        if ($request->hasValidSignature()) {
            return $this->serveFile($downloadSource);
        }

        if ($request->has('signature')) {
            return response()->json([
                'code' => 'DOWNLOAD_LINK_EXPIRED',
                'error' => 'This download link has expired.',
                'message' => 'Return to the title and request the download again.',
                'link_expired' => true,
            ], 403);
        }

        $user = Auth::guard('sanctum')->user();
        $denial = $this->accessDenial($downloadable, $user);
        if ($denial !== null) {
            return response()->json($denial['body'], $denial['status']);
        }

        return $this->serveFile($downloadSource);
    }

    private function validatedDownloadable(DownloadSource $downloadSource): mixed
    {
        if (! $downloadSource->is_active) {
            return response()->json([
                'code' => 'DOWNLOAD_SOURCE_UNAVAILABLE',
                'error' => 'Download source is not available',
                'message' => 'This file is temporarily unavailable. Try another quality or try again later.',
                'retryable' => true,
            ], 404);
        }

        $sourceContent = $downloadSource->downloadable;
        if (! $sourceContent) {
            return response()->json([
                'code' => 'DOWNLOAD_SOURCE_UNAVAILABLE',
                'error' => 'Content not found',
                'message' => 'The title attached to this download could not be found.',
            ], 404);
        }

        $media = $this->mediaAccess->resolveMedia($sourceContent);
        if (! $media) {
            return response()->json([
                'code' => 'DOWNLOAD_SOURCE_UNAVAILABLE',
                'error' => 'Content not found',
                'message' => 'The title attached to this download could not be found.',
            ], 404);
        }

        if (! app(\App\Services\CatalogVisibilityService::class)->isVisible($media)) {
            return response()->json([
                'code' => 'CATALOGUE_UNAVAILABLE',
                'error' => 'Content unavailable',
                'message' => 'This title is not available on this device.',
            ], 404);
        }

        if (($sourceContent->content_status ?? 'published') === 'dmca_removed'
            || ($media->content_status ?? 'published') === 'dmca_removed') {
            return response()->json($this->restrictedPayload(), 403);
        }

        if ($sourceContent->download_enabled === false || $media->download_enabled === false) {
            return response()->json([
                'code' => 'DOWNLOADS_DISABLED',
                'error' => 'Downloads are not enabled for this title.',
                'message' => 'You can continue streaming this title while downloads are unavailable.',
                'downloads_disabled' => true,
            ], 403);
        }

        return $media;
    }

    /**
     * @return array{status:int,body:array<string,mixed>}|null
     */
    private function accessDenial(mixed $downloadable, mixed $user): ?array
    {
        $result = $this->mediaAccess->evaluate($downloadable, $user, false);
        if ((bool) ($result['has_access'] ?? false)) {
            return null;
        }

        $status = (int) ($result['http_status'] ?? 403);
        unset($result['http_status']);

        return [
            'status' => $status,
            'body' => array_merge($result, [
                'error' => $result['reason'] ?? 'Access denied',
                'message' => $result['message'] ?? $result['reason'] ?? 'Access denied',
            ]),
        ];
    }

    private function temporaryObjectStorageUrl(DownloadSource $downloadSource, mixed $expiresAt): ?string
    {
        $remoteUrl = $this->remoteUrl($downloadSource);
        if (! $remoteUrl) {
            Log::warning('download.storage_url_missing', [
                'download_source_id' => $downloadSource->id,
                'storage_target_key' => $downloadSource->storage_target_key,
            ]);

            return null;
        }

        $storedTargetKey = trim((string) $downloadSource->storage_target_key);
        $candidates = [];

        if ($storedTargetKey !== '') {
            try {
                $targetKey = $this->storageTargets->normalizeStoredKey($storedTargetKey);
                $this->storageTargets->findOrFail($targetKey);
                $service = $this->serviceForTarget($targetKey);
                if (! $service->isContaboPublicUrl($remoteUrl)) {
                    Log::warning('download.storage_target_mismatch', [
                        'download_source_id' => $downloadSource->id,
                        'storage_target_key' => $targetKey,
                        'host' => parse_url($remoteUrl, PHP_URL_HOST),
                    ]);

                    return null;
                }
                $candidates[$targetKey] = $service;
            } catch (\Throwable $error) {
                Log::warning('download.storage_target_unavailable', [
                    'download_source_id' => $downloadSource->id,
                    'storage_target_key' => $storedTargetKey,
                    'exception' => $error::class,
                    'message' => 'The recorded storage target is not available.',
                ]);

                return null;
            }
        } else {
            // Legacy records have no target key. Match configured, bucket-
            // specific URL mappings and sign only when exactly one owns it.
            foreach ($this->storageTargets->all() as $target) {
                try {
                    $service = $this->serviceForTarget($target->key);
                    if ($service->isContaboPublicUrl($remoteUrl)) {
                        $candidates[$target->key] = $service;
                    }
                } catch (\Throwable) {
                    // An unrelated optional target cannot block this request.
                }
            }
        }

        if ($candidates === []) {
            Log::warning('download.storage_url_unrecognized', [
                'download_source_id' => $downloadSource->id,
                'storage_target_key' => $downloadSource->storage_target_key,
                'host' => parse_url($remoteUrl, PHP_URL_HOST),
            ]);

            return null;
        }

        if (count($candidates) !== 1) {
            Log::warning('download.storage_url_ambiguous', [
                'download_source_id' => $downloadSource->id,
                'storage_target_keys' => array_keys($candidates),
                'host' => parse_url($remoteUrl, PHP_URL_HOST),
            ]);

            return null;
        }

        $targetKey = array_key_first($candidates);
        $service = $candidates[$targetKey];
        $objectKey = $service->objectKeyFromPublicUrl($remoteUrl);
        if (! $objectKey) {
            Log::warning('download.storage_object_key_missing', [
                'download_source_id' => $downloadSource->id,
                'storage_target_key' => $targetKey,
                'host' => parse_url($remoteUrl, PHP_URL_HOST),
            ]);

            return null;
        }

        if (! $service->isConfigured()) {
            Log::warning('download.storage_not_configured', [
                'download_source_id' => $downloadSource->id,
                'storage_target_key' => $targetKey,
                'reason' => $service->configurationError(),
            ]);

            return null;
        }

        try {
            $url = Storage::disk($service->diskName())->temporaryUrl(
                $objectKey,
                $expiresAt,
                [
                    'ResponseContentDisposition' => 'attachment; filename="'.$this->downloadFilename($downloadSource, $remoteUrl).'"',
                    'ResponseContentType' => 'application/octet-stream',
                ],
            );

            if ((bool) config('services.downloads.log_issued_urls', false)) {
                Log::debug('download.temporary_object_url_issued', [
                    'download_source_id' => $downloadSource->id,
                    'storage_target_key' => $targetKey,
                    'host' => parse_url($remoteUrl, PHP_URL_HOST),
                ]);
            }

            return $url;
        } catch (\Throwable $error) {
            Log::warning('download.temporary_object_url_failed', [
                'download_source_id' => $downloadSource->id,
                'storage_target_key' => $targetKey,
                'host' => parse_url($remoteUrl, PHP_URL_HOST),
                'exception' => $error::class,
                'message' => $error->getMessage(),
            ]);

            return null;
        }
    }

    private function serviceForTarget(string $targetKey): ContaboObjectStorageService
    {
        return $targetKey === $this->storageTargets->legacyKey()
            ? $this->contaboStorage
            : $this->contaboStorage->forTarget($targetKey);
    }

    private function remoteUrl(DownloadSource $downloadSource): ?string
    {
        foreach ([$downloadSource->url, $downloadSource->file_path] as $candidate) {
            if (! is_string($candidate) || trim($candidate) === '') {
                continue;
            }

            $candidate = trim($candidate);
            if (str_starts_with($candidate, 'http://') || str_starts_with($candidate, 'https://')) {
                return $candidate;
            }

            if ($downloadSource->type === 'url') {
                return 'https://'.$candidate;
            }
        }

        return null;
    }

    private function downloadFilename(DownloadSource $downloadSource, ?string $url = null): string
    {
        $path = $url ? (string) parse_url($url, PHP_URL_PATH) : (string) $downloadSource->file_path;
        $extension = $downloadSource->format ?: pathinfo($path, PATHINFO_EXTENSION) ?: 'mp4';
        $title = optional($downloadSource->downloadable)->title;
        $quality = $downloadSource->quality ?: null;
        $baseName = trim(collect([$title, $quality])->filter()->implode(' '));
        if ($baseName === '') {
            $baseName = $downloadSource->label ?: pathinfo($path, PATHINFO_FILENAME) ?: 'download';
        }

        $safeBaseName = preg_replace('/[^a-zA-Z0-9._ -]/', '', $baseName);
        $safeBaseName = trim(preg_replace('/\s+/', ' ', (string) $safeBaseName)) ?: 'download';
        $safeExtension = preg_replace('/[^a-zA-Z0-9]/', '', $extension) ?: 'mp4';

        return $safeBaseName.'.'.$safeExtension;
    }

    private function serveFile(DownloadSource $downloadSource)
    {
        $deliveryUrl = $this->temporaryObjectStorageUrl($downloadSource, now()->addHours(24));
        if ($deliveryUrl !== null) {
            return redirect()->away($deliveryUrl, 302)->header('Cache-Control', 'no-store, private');
        }

        if (($response = $this->localAccelResponse($downloadSource)) !== null) {
            return $response;
        }

        return $this->deliveryUnavailable($downloadSource);
    }

    private function canUseLocalAccelDelivery(DownloadSource $downloadSource): bool
    {
        return trim((string) config('services.downloads.local_accel_internal_prefix', '')) !== ''
            && $this->localAccelRelativePath($downloadSource) !== null;
    }

    private function localAccelResponse(DownloadSource $downloadSource): ?\Illuminate\Http\Response
    {
        $prefix = trim((string) config('services.downloads.local_accel_internal_prefix', ''), '/');
        $relativePath = $this->localAccelRelativePath($downloadSource);
        if ($prefix === '' || $relativePath === null) {
            return null;
        }

        $encodedPath = implode('/', array_map('rawurlencode', explode('/', $relativePath)));
        $filename = $this->downloadFilename($downloadSource);

        if ((bool) config('services.downloads.log_issued_urls', false)) {
            Log::debug('download.local_accel_issued', [
                'download_source_id' => $downloadSource->id,
                'internal_location' => '/'.$prefix,
            ]);
        }

        return response('', 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-store',
            'X-Accel-Redirect' => '/'.$prefix.'/'.$encodedPath,
        ]);
    }

    private function localAccelRelativePath(DownloadSource $downloadSource): ?string
    {
        $path = trim((string) $downloadSource->file_path);
        if ($path === '' || str_contains($path, '://') || str_contains($path, "\0")) {
            return null;
        }

        $path = str_replace('\\', '/', ltrim($path, '/'));
        $segments = explode('/', $path);
        if ($segments === [] || in_array('', $segments, true)
            || in_array('.', $segments, true) || in_array('..', $segments, true)) {
            return null;
        }

        return implode('/', $segments);
    }

    private function deliveryUnavailable(DownloadSource $downloadSource): \Illuminate\Http\JsonResponse
    {
        Log::warning('download.delivery_unavailable', [
            'download_source_id' => $downloadSource->id,
            'storage_target_key' => $downloadSource->storage_target_key,
            'type' => $downloadSource->type,
        ]);

        return response()->json([
            'code' => 'DOWNLOAD_DELIVERY_UNAVAILABLE',
            'error' => 'Download delivery is temporarily unavailable.',
            'message' => 'We could not issue a secure download link. Try again shortly or choose another quality.',
            'retryable' => true,
        ], 503);
    }
}
