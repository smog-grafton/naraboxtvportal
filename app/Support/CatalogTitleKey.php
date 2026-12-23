<?php

namespace App\Support;

/**
 * NaraBox lists the same film once per VJ translation, with the VJ in the
 * title ("Tehran - VJ Junior", "Ramayana: Rise of a Legend - VJ Shield (Part 1)").
 * Discovery surfaces should show a film once, so they compare base titles.
 */
final class CatalogTitleKey
{
    /** Display title without the translator suffix: "Tehran - VJ Junior" → "Tehran". */
    public static function display(?string $title): string
    {
        $value = trim((string) $title);
        if ($value === '') {
            return '';
        }

        $stripped = preg_replace('/\s*(?:[-–—|:]\s*|\(\s*|\[\s*)(?:translated\s+by\s+)?vj\b.*$/iu', '', $value);
        $stripped = trim((string) $stripped, " \t\n\r\0\x0B-–—|:");

        return $stripped !== '' ? $stripped : $value;
    }

    /** Comparison key: lower-case base title with punctuation and "complete/season" noise removed. */
    public static function base(?string $title): string
    {
        $display = mb_strtolower(self::display($title));
        $display = preg_replace('/\b(?:complete|full\s+series|season\s*\d+|s\d{1,2})\b/u', ' ', $display) ?? $display;
        $display = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $display) ?? $display;

        return trim(preg_replace('/\s+/u', ' ', $display) ?? $display);
    }
}
