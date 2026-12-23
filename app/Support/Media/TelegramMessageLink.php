<?php

namespace App\Support\Media;

/**
 * Portal-side validation for a Telegram message link.
 *
 * It mirrors the link shapes Teletyde's parse_telegram_reference() accepts
 * (t.me/c/<channel>/[<topic>/]<message>, t.me/<username>/[<topic>/]<message>
 * and tg: deep links), so an obviously unusable link is rejected inline
 * before any record is written instead of failing later at dispatch.
 */
final class TelegramMessageLink
{
    private const WEB_HOSTS = ['t.me', 'www.t.me', 'telegram.me', 'telegram.dog'];

    public static function normalize(?string $value): ?string
    {
        $candidate = rtrim(trim((string) $value), " \t\n\r\0\x0B.,;:!?)]}>'\"");
        if ($candidate === '') {
            return null;
        }

        if (preg_match('~^(?:www\.)?(?:t\.me|telegram\.me|telegram\.dog)/~i', $candidate)) {
            $candidate = 'https://'.$candidate;
        }

        return $candidate;
    }

    public static function isValid(?string $value): bool
    {
        $candidate = self::normalize($value);
        if ($candidate === null) {
            return false;
        }

        if (preg_match('~^tg://(?:privatepost|resolve)\?~i', $candidate)) {
            return (bool) preg_match('~[?&]post=\d+~i', $candidate);
        }

        $parts = parse_url($candidate);
        if (! is_array($parts) || ! in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)) {
            return false;
        }
        if (! in_array(strtolower((string) ($parts['host'] ?? '')), self::WEB_HOSTS, true)) {
            return false;
        }

        $segments = array_values(array_filter(explode('/', (string) ($parts['path'] ?? '')), 'strlen'));
        if (strtolower($segments[0] ?? '') === 'c') {
            return in_array(count($segments), [3, 4], true)
                && self::allDigits(array_slice($segments, 1));
        }

        return in_array(count($segments), [2, 3], true)
            && preg_match('/^[A-Za-z][A-Za-z0-9_]{3,}$/', $segments[0]) === 1
            && self::allDigits(array_slice($segments, 1));
    }

    /** True for anything that is plainly meant as a Telegram link, valid or not. */
    public static function looksLikeTelegram(?string $value): bool
    {
        $candidate = strtolower(trim((string) $value));

        return $candidate !== ''
            && (bool) preg_match('~^(?:tg:|(?:https?://)?(?:www\.)?(?:t\.me|telegram\.me|telegram\.dog)(?:/|$))~', $candidate);
    }

    /** @param  array<int, string>  $values */
    private static function allDigits(array $values): bool
    {
        foreach ($values as $value) {
            if (! ctype_digit($value)) {
                return false;
            }
        }

        return true;
    }
}
