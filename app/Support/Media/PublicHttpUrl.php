<?php

namespace App\Support\Media;

/**
 * The portal's safe network fetch policy for operator-supplied media URLs:
 * HTTP(S) only, no credentials in the URL, and no loopback, private,
 * link-local or reserved destinations (checked on the literal host and on
 * every resolved address). Extracted from CdnFetchProxyController so remote
 * source creation and the fetch proxy share one rule.
 */
final class PublicHttpUrl
{
    /** @var (callable(string): array<int, string>|false)|null */
    private static $resolver = null;

    /** Test seam: resolve host names without real DNS. */
    public static function resolveHostsUsing(?callable $resolver): void
    {
        self::$resolver = $resolver;
    }

    public static function isAllowed(?string $url): bool
    {
        return self::rejectionReason($url) === null;
    }

    public static function rejectionReason(?string $url): ?string
    {
        $url = trim((string) $url);
        if ($url === '' || ! filter_var($url, FILTER_VALIDATE_URL)) {
            return 'Enter a complete HTTP or HTTPS URL.';
        }

        $parts = parse_url($url);
        if (! is_array($parts)) {
            return 'Enter a complete HTTP or HTTPS URL.';
        }

        if (! in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)) {
            return 'Only HTTP and HTTPS URLs are supported.';
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'Remove credentials from the URL.';
        }

        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            return 'Private or local network addresses are not allowed.';
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return self::isPrivateOrReservedIp($host) ? 'Private or local network addresses are not allowed.' : null;
        }

        $resolved = self::$resolver ? (self::$resolver)($host) : gethostbynamel($host);
        if (! is_array($resolved) || $resolved === []) {
            return 'The URL host could not be resolved.';
        }

        foreach ($resolved as $ip) {
            if (self::isPrivateOrReservedIp($ip)) {
                return 'Private or local network addresses are not allowed.';
            }
        }

        return null;
    }

    private static function isPrivateOrReservedIp(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }
}
