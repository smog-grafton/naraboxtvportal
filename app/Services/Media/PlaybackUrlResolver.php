<?php

namespace App\Services\Media;

final class PlaybackUrlResolver
{
    public function resolve(?string $url): ?string
    {
        if ($url === null || $url === '' || ! config('media.contabo_public_proxy.enabled', true)) {
            return $url;
        }

        $parts = parse_url($url);
        $originHost = (string) config('media.contabo_public_proxy.origin_host');
        if (! is_array($parts)
            || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || strcasecmp($parts['host'] ?? '', $originHost) !== 0
            || $originHost === ''
            || isset($parts['user']) || isset($parts['pass'])
        ) {
            return $url;
        }

        $base = rtrim((string) config('media.contabo_public_proxy.public_base_url'), '/');
        $target = parse_url($base);
        // A gateway is an HTTP(S) origin, never a bucket path or query prefix.
        if (! is_array($target)
            || ! in_array(strtolower($target['scheme'] ?? ''), ['http', 'https'], true)
            || empty($target['host'])
            || isset($target['user']) || isset($target['pass'])
            || isset($target['path']) || isset($target['query']) || isset($target['fragment'])
        ) {
            return $url;
        }

        // Match only the authority after checking the parsed hostname. Copy the
        // entire suffix without decoding/re-encoding paths or signed queries.
        if (! preg_match('~\Ahttps?://[^/?#]+~i', $url, $matches)) {
            return $url;
        }

        return $base.substr($url, strlen($matches[0]));
    }

    /**
     * Serialize a playback manifest, source, or list of qualities at the public
     * response boundary. Deliberately exclude downloads and storage metadata.
     */
    public function resolvePlayback(?array $playback): ?array
    {
        if ($playback === null) {
            return null;
        }

        foreach ($playback as $key => $value) {
            if (is_string($value) && in_array($key, [
                'url', 'hls_master_url', 'hls_url', 'mp4_play_url', 'mp4_url',
                'direct_play_url', 'preview_url',
            ], true)) {
                $playback[$key] = $this->resolve($value);
            } elseif (is_array($value) && (is_int($key) || in_array($key, [
                'sources', 'qualities', 'locked_qualities', 'bunny_stream',
            ], true))) {
                $playback[$key] = $this->resolvePlayback($value);
            }
        }

        return $playback;
    }
}
