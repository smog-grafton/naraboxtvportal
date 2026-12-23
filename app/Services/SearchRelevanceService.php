<?php

namespace App\Services;

use App\Services\Search\TitleMatcher;
use Illuminate\Support\Str;

class SearchRelevanceService
{
    /**
     * Rank what the viewer typed against a catalogue item. Title matches are
     * deliberately worth much more than incidental description/genre/VJ hits.
     */
    public function score(
        string $query,
        string $title,
        ?string $description = null,
        array $genres = [],
        ?string $vjName = null,
        ?string $alternativeTitle = null,
    ): int {
        $needle = $this->normalize($query);
        $haystack = $this->normalize($title);

        if ($needle === '' || $haystack === '') {
            return 0;
        }

        $score = 0;
        $titleNeedle = $this->normalize($this->titleIntent($query));
        $vjText = $this->normalize($vjName ?? '');
        $compositeTitles = array_values(array_filter([
            $vjText !== '' ? $haystack.' '.$vjText : '',
            $vjText !== '' ? $haystack.' by '.$vjText : '',
        ]));

        if ($haystack === $needle) {
            $score = 100_000;
        } elseif (in_array($needle, $compositeTitles, true)) {
            $score = 99_000;
        } elseif ($titleNeedle !== '' && $this->withoutLeadingArticle($haystack) === $this->withoutLeadingArticle($titleNeedle)) {
            // Viewers routinely add or omit leading articles ("the", "a",
            // "an"). Keep that catalogue title immediately below exact text.
            $score = 98_000;
        } elseif ($titleNeedle !== '' && $haystack === $titleNeedle) {
            // A UI query such as "Movie Name - VJ Mark" is still an exact
            // title request even though the catalogue stores VJ separately.
            $score = 97_000;
        } elseif ($titleNeedle !== '' && str_starts_with($haystack, $titleNeedle.' ')) {
            $score = 92_000;
        } elseif ($titleNeedle !== '' && $this->containsWholePhrase($haystack, $titleNeedle)) {
            $score = 86_000;
        } elseif ($titleNeedle !== '' && str_contains($haystack, $titleNeedle)) {
            $score = 80_000;
        } elseif (str_starts_with($haystack, $needle.' ')) {
            $score = 92_000;
        } elseif ($this->containsWholePhrase($haystack, $needle)) {
            $score = 86_000;
        } elseif (str_contains($haystack, $needle)) {
            $score = 80_000;
        } elseif (str_contains(str_replace(' ', '', $haystack), str_replace(' ', '', $needle))) {
            $score = 76_000;
        }

        $queryTokens = $this->tokens($titleNeedle !== '' ? $titleNeedle : $needle);
        $titleTokens = $this->tokens($haystack);
        if ($queryTokens !== []) {
            $matchedAll = true;
            $tokenScore = 0;
            foreach ($queryTokens as $queryToken) {
                if (in_array($queryToken, $titleTokens, true)) {
                    $tokenScore += 8_000;

                    continue;
                }

                if ($this->anyTokenStartsWith($titleTokens, $queryToken)) {
                    $tokenScore += 6_000;

                    continue;
                }

                if ($this->anyTokenContains($titleTokens, $queryToken)) {
                    $tokenScore += 3_000;

                    continue;
                }

                if ($this->anyTokenIsCloseTo($titleTokens, $queryToken)) {
                    $tokenScore += 2_000;

                    continue;
                }

                $matchedAll = false;
            }

            if ($matchedAll) {
                $score = max($score, min(75_000, 55_000 + $tokenScore));
            }
        }

        $alternative = $this->normalize($alternativeTitle ?? '');
        if ($alternative !== '') {
            if ($alternative === $needle) {
                $score = max($score, 66_000);
            } elseif (str_starts_with($alternative, $needle.' ')) {
                $score = max($score, 63_000);
            } elseif ($this->containsWholePhrase($alternative, $needle) || str_contains($alternative, $needle)) {
                $score = max($score, 58_000);
            }
        }

        $descriptionText = $this->normalize($description ?? '');
        if ($descriptionText !== '' && str_contains($descriptionText, $needle)) {
            $score += 2_000;
        }

        $genreText = $this->normalize(implode(' ', $genres));
        if ($genreText !== '' && str_contains($genreText, $needle)) {
            $score += 4_000;
        }

        if ($vjText !== '' && (str_contains($vjText, $needle) || str_contains($needle, $vjText))) {
            $score += 3_000;
        }

        // Prefer the tighter title when the semantic match tier is identical.
        return $score + max(0, 500 - abs(mb_strlen($haystack) - mb_strlen($needle)));
    }

    /**
     * Points for a title found by the typo-tolerant matcher, on the same scale
     * as score(): a real match always outranks a guess of the same strength.
     *
     * @param  array{score: float, kind: string, vj: bool}  $hit
     */
    public function matchPoints(array $hit): int
    {
        $strength = min(1.0, max(0.0, $hit['score']));
        $points = match ($hit['kind']) {
            TitleMatcher::EXACT => 100_000,
            // "motor" begins Motor City; it begins The Motor Story only after dropping "The".
            TitleMatcher::PREFIX => $hit['score'] >= TitleMatcher::BEGINNING ? 92_000 : 88_000,
            TitleMatcher::WORDS => 70_000 + (int) round(5_000 * $strength),
            default => 30_000 + (int) round(48_000 * $strength),
        };

        // The viewer named this translator, so their version leads.
        return $points + (int) round(500 * $strength) + ($hit['vj'] ? 5_000 : 0);
    }

    /**
     * Extract the catalogue-title portion from common viewer input such as
     * "The Man Who Knew Infinity - VJ Mark" or "... by VJ Mark".
     */
    public function titleIntent(string $query): string
    {
        $raw = trim(Str::ascii($query));
        if ($raw === '') {
            return '';
        }

        $parts = preg_split('/\s+(?:-|\x{2013}|\x{2014}|:)\s+/u', $raw) ?: [];
        if (count($parts) >= 2) {
            $suffix = $this->normalize((string) end($parts));
            if (preg_match('/^vj\s+[a-z0-9]/', $suffix) === 1) {
                array_pop($parts);
                $candidate = trim(implode(' - ', $parts));
                if ($candidate !== '') {
                    return $candidate;
                }
            }
        }

        if (preg_match('/^(.+?)\s+by\s+vj\s+[\p{L}\p{N}][\p{L}\p{N}\s._\'-]*$/iu', $raw, $match) === 1) {
            $candidate = trim((string) ($match[1] ?? ''));
            if ($candidate !== '') {
                return $candidate;
            }
        }

        return $raw;
    }

    private function normalize(string $value): string
    {
        // "Zootopia+" is a different title from "Zootopia".
        $ascii = str_replace('+', ' plus ', Str::ascii(Str::lower(trim($value))));

        return trim(preg_replace('/[^a-z0-9]+/', ' ', $ascii) ?? '');
    }

    private function withoutLeadingArticle(string $value): string
    {
        return preg_replace('/^(?:the|a|an)\s+/', '', $value) ?? $value;
    }

    /** @return list<string> */
    private function tokens(string $value): array
    {
        return array_values(array_filter(explode(' ', $value), static fn (string $token) => $token !== ''));
    }

    private function containsWholePhrase(string $haystack, string $needle): bool
    {
        return str_contains(' '.$haystack.' ', ' '.$needle.' ');
    }

    /** @param list<string> $tokens */
    private function anyTokenStartsWith(array $tokens, string $needle): bool
    {
        foreach ($tokens as $token) {
            if (str_starts_with($token, $needle)) {
                return true;
            }
        }

        return false;
    }

    /** @param list<string> $tokens */
    private function anyTokenContains(array $tokens, string $needle): bool
    {
        foreach ($tokens as $token) {
            if (str_contains($token, $needle)) {
                return true;
            }
        }

        return false;
    }

    /** @param list<string> $tokens */
    private function anyTokenIsCloseTo(array $tokens, string $needle): bool
    {
        $length = strlen($needle);
        if ($length < 4) {
            return false;
        }

        $maximumDistance = $length >= 8 ? 2 : 1;
        foreach ($tokens as $token) {
            if (abs(strlen($token) - $length) <= $maximumDistance
                && levenshtein($token, $needle) <= $maximumDistance) {
                return true;
            }
        }

        return false;
    }
}
