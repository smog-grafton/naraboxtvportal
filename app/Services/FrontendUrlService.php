<?php

namespace App\Services;

use RuntimeException;

class FrontendUrlService
{
    /**
     * Return the validated public frontend base URL without a trailing slash.
     *
     * FRONTEND_URL is intentionally not given a fallback. A missing or unsafe
     * value must be visible, especially when this service is used for a
     * customer-facing redirect or email link.
     */
    public function baseUrl(): string
    {
        $configured = trim((string) config('app.frontend_url', ''));

        if ($configured === '') {
            throw new RuntimeException('FRONTEND_URL is required to generate a frontend URL.');
        }

        $parts = parse_url($configured);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(rtrim((string) ($parts['host'] ?? ''), '.'));
        $environment = strtolower((string) config('app.env', 'production'));

        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw new RuntimeException('FRONTEND_URL must be a valid http or https URL.');
        }

        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new RuntimeException('FRONTEND_URL must not contain credentials, a query string, or a fragment.');
        }

        if ($this->isProductionEnvironment($environment)) {
            if ($scheme !== 'https') {
                throw new RuntimeException('FRONTEND_URL must use HTTPS in production.');
            }

            if ($this->isLoopbackHost($host)) {
                throw new RuntimeException('FRONTEND_URL must not point to a localhost or loopback host in production.');
            }
        }

        return rtrim($configured, '/');
    }

    /**
     * Build a frontend URL from a relative path and optional query values.
     */
    public function url(string $path = '/', array $query = []): string
    {
        if ($path === '' || $path[0] !== '/' || str_starts_with($path, '//')) {
            throw new RuntimeException('Frontend URL paths must be relative paths beginning with a single slash.');
        }

        $url = $this->baseUrl().'/'.ltrim($path, '/');

        if ($query !== []) {
            $url .= (str_contains($url, '?') ? '&' : '?').http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }

        return $url;
    }

    public function host(): string
    {
        return strtolower((string) parse_url($this->baseUrl(), PHP_URL_HOST));
    }

    private function isProductionEnvironment(string $environment): bool
    {
        return ! in_array($environment, ['local', 'development', 'dev', 'testing'], true);
    }

    private function isLoopbackHost(string $host): bool
    {
        if (in_array($host, ['localhost', 'localhost.localdomain', 'ip6-localhost', '0.0.0.0', '::', '[::]'], true)) {
            return true;
        }

        if (str_ends_with($host, '.localhost')) {
            return true;
        }

        $ip = filter_var($host, FILTER_VALIDATE_IP);
        if ($ip === false) {
            return false;
        }

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            ? str_starts_with($ip, '127.')
            : in_array($ip, ['::1', '::'], true);
    }
}
