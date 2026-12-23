<?php

namespace App\Services\Search;

use Illuminate\Support\Str;

/**
 * One way of writing a title, however it was typed: "Spider-Man", "spider man"
 * and "SPIDERMAN" compare equal, "&" is "and", "II" is "2", and the "VJ Junior"
 * suffix that many catalogue titles carry is set aside.
 */
final class TitleText
{
    private const NUMERALS = [
        'ii' => '2', 'iii' => '3', 'iv' => '4', 'vi' => '6', 'vii' => '7', 'viii' => '8', 'ix' => '9', 'xi' => '11', 'xii' => '12', 'xiii' => '13',
        'one' => '1', 'two' => '2', 'three' => '3', 'four' => '4', 'five' => '5', 'six' => '6', 'seven' => '7', 'eight' => '8', 'nine' => '9', 'ten' => '10',
    ];

    public static function normalize(?string $value): string
    {
        $text = Str::lower(Str::ascii(trim((string) $value)));
        $text = str_replace(['&', '+', "'", '`', '"'], [' and ', ' plus ', '', '', ''], $text);
        $text = trim(preg_replace('/[^a-z0-9]+/', ' ', $text) ?? '');
        if ($text === '') {
            return '';
        }

        return implode(' ', array_map(static fn (string $word): string => self::NUMERALS[$word] ?? $word, explode(' ', $text)));
    }

    /** A catalogue title without its translator: "Zootopia 2 - VJ Junior" becomes "zootopia 2". */
    public static function title(?string $value): string
    {
        $text = self::normalize($value);
        $bare = trim(preg_replace('/\s+(?:by\s+)?vj\s+\S.*$/', '', $text) ?? $text);

        return $bare !== '' ? $bare : $text;
    }

    public static function vj(?string $value): string
    {
        return trim(preg_replace('/^vj\s+/', '', self::normalize($value)) ?? '');
    }

    public static function withoutArticle(string $text): string
    {
        return preg_replace('/^(?:the|a|an)\s+/', '', $text) ?? $text;
    }

    public static function compact(string $text): string
    {
        return str_replace(' ', '', $text);
    }
}
