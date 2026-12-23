<?php

namespace App\Http\Controllers;

use App\Services\Storage\LaravelAssetUrlResolver;
use App\Services\Storage\StorageTargetRegistry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class AdminMediaPreviewController extends Controller
{
    public function __invoke(Request $request, LaravelAssetUrlResolver $resolver, StorageTargetRegistry $targets)
    {
        $value = $request->validate(['value' => ['required', 'string', 'max:2048']])['value'];
        $url = $resolver->publicUrl($value);
        $stream = null;
        $bases = [url(Storage::disk('legacy_public')->url('')) => 'legacy_public'];
        foreach ($targets->all() as $target) {
            $bases[$target->publicObjectUrl('')] = $target->disk;
        }

        foreach ($bases as $base => $disk) {
            $prefix = rtrim($base, '/').'/';
            if (! str_starts_with($url, $prefix)) {
                continue;
            }
            $path = rawurldecode(substr($url, strlen($prefix)));
            abort_if(str_contains($path, '..') || str_contains($path, '\\'), 400);
            $stream = Storage::disk($disk)->readStream($path);
            break;
        }

        if (is_resource($stream)) {
            try {
                $body = stream_get_contents($stream, 10 * 1024 * 1024 + 1);
            } finally {
                fclose($stream);
            }
        } elseif (str_starts_with($url, 'https://image.tmdb.org/t/p/')) {
            $response = Http::connectTimeout(5)->timeout(20)
                ->withOptions(['stream' => true, 'allow_redirects' => false])->get($url);
            abort_unless($response->successful(), 404);
            $body = $response->toPsrResponse()->getBody()->read(10 * 1024 * 1024 + 1);
        } else {
            abort(404, 'Artwork could not be read from its configured storage location.');
        }

        abort_if(strlen($body) > 10 * 1024 * 1024, 413);
        $info = @getimagesizefromstring($body);
        abort_unless($info && in_array($info['mime'], ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif'], true), 415);

        return response($body)->header('Content-Type', $info['mime'])
            ->header('Cache-Control', 'private, max-age=300')->header('X-Content-Type-Options', 'nosniff');
    }
}
