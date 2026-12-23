<?php

namespace App\Services\Search;

/**
 * Finds catalogue titles from what a viewer typed, including misspellings
 * ("zotopia"), missing spaces ("spiderman"), unfinished words ("aveng") and a
 * translator's name mixed in ("junior zootopia").
 *
 * Pure: it works on an in-memory list, so it is quick and easy to test. Every
 * distinct word in the catalogue is compared with each typed word once; titles
 * are then scored by looking their words up.
 *
 * @phpstan-type Row array{0: string, 1: int, 2: string, 3: string, 4: string, 5: float}
 * @phpstan-type Hit array{type: string, id: int, score: float, kind: string, vj: bool}
 */
final class TitleMatcher
{
    public const EXACT = 'exact';

    public const PREFIX = 'prefix';

    public const WORDS = 'words';

    public const CLOSE = 'close';

    /** A title that starts with the typed text, before the bonus for a short title. */
    public const BEGINNING = 0.93;

    /** Below this a title only shares a vague resemblance with the query. */
    private const MINIMUM = 0.62;

    private const FILLER = ['the', 'a', 'an', 'of', 'and', 'in', 'on', 'to', 'for', 'by', 'at', 'movie', 'film', 'series', 'season', 'episode', 'full'];

    /** @var array<int|string, list<int>> word => row numbers */
    private array $postings = [];

    /** @var array<string, true> */
    private array $vjs = [];

    /** @param list<Row> $rows [type, id, title, original title, vj, popularity], all normalized */
    public function __construct(private readonly array $rows)
    {
        foreach ($rows as $number => $row) {
            foreach (array_unique(explode(' ', trim($row[2].' '.$row[3]))) as $word) {
                $this->postings[$word][] = $number;
            }
            if ($row[4] !== '') {
                $this->vjs[$row[4]] = true;
            }
        }
    }

    /** @return list<Hit> best first */
    public function match(string $query, int $limit = 60): array
    {
        $text = TitleText::normalize($query);
        if (strlen(TitleText::compact($text)) < 2) {
            return [];
        }

        $best = [];
        foreach ($this->interpretations($text) as [$title, $vj]) {
            foreach ($this->matchTitle($title) as $number => [$score, $kind]) {
                $sameVj = $vj !== null && $this->rows[$number][4] === $vj;
                // The translator was named: their version leads, the others still follow.
                $score = $vj === null ? $score : ($sameVj ? min(1.0, $score) + 0.06 : $score - 0.02);
                if (! isset($best[$number]) || $score > $best[$number][0]) {
                    $best[$number] = [$score, $kind, $sameVj];
                }
            }
        }

        uksort($best, fn (int $a, int $b): int => ($best[$b][0] <=> $best[$a][0])
            ?: ($this->rows[$b][5] <=> $this->rows[$a][5])
            ?: ($this->rows[$a][1] <=> $this->rows[$b][1]));

        $hits = [];
        foreach (array_slice($best, 0, $limit, true) as $number => [$score, $kind, $sameVj]) {
            $hits[] = ['type' => $this->rows[$number][0], 'id' => $this->rows[$number][1], 'score' => $score, 'kind' => $kind, 'vj' => $sameVj];
        }

        return $hits;
    }

    /**
     * "vj junior zootopia", "zootopia junior" and "zootopia by vj junior" all
     * name a title and a translator. The plain reading is always kept as well,
     * because "Junior" is also a film.
     *
     * @return list<array{0: string, 1: ?string}>
     */
    private function interpretations(string $text): array
    {
        $readings = [];
        if (! preg_match('/(?:^|\s)vj(?:\s|$)/', $text)) {
            $readings[] = [$text, null];
        }
        $words = array_values(array_filter(explode(' ', $text), static fn (string $word): bool => $word !== 'vj' && $word !== 'by'));
        $count = count($words);
        for ($length = min(2, $count - 1); $length >= 1; $length--) {
            foreach ([0, $count - $length] as $start) {
                $vj = $this->vjNamed(implode(' ', array_slice($words, $start, $length)));
                if ($vj === null) {
                    continue;
                }
                $rest = $words;
                array_splice($rest, $start, $length);
                $readings[] = [implode(' ', $rest), $vj];
            }
        }

        return $readings !== [] ? $readings : [[implode(' ', $words) ?: $text, null]];
    }

    private function vjNamed(string $name): ?string
    {
        if (isset($this->vjs[$name])) {
            return $name;
        }
        if (strlen($name) < 5) {
            return null;
        }
        foreach ($this->vjs as $vj => $_) {
            if (self::distance($name, (string) $vj, 1) <= 1) {
                return (string) $vj;
            }
        }

        return null;
    }

    /** @return array<int, array{0: float, 1: string}> row number => [score, kind] */
    private function matchTitle(string $query): array
    {
        $compact = TitleText::compact($query);
        $bare = TitleText::compact(TitleText::withoutArticle($query));
        $length = strlen($compact);
        if ($length < 2) {
            return [];
        }

        $results = [];
        $keep = static function (int $number, float $score, string $kind) use (&$results): void {
            if ($score >= self::MINIMUM && (! isset($results[$number]) || $score > $results[$number][0])) {
                $results[$number] = [$score, $kind];
            }
        };

        // 1. The title as one run of letters: spaces and hyphens stop mattering.
        $sound = strlen($bare) >= 5 && ! ctype_digit($bare) ? metaphone($bare) : '';
        $slack = $length < 5 ? 0 : ($length < 8 ? 1 : ($length < 14 ? 2 : 3));
        foreach ($this->rows as $number => $row) {
            foreach ($row[3] !== '' && $row[3] !== $row[2] ? [$row[2], $row[3]] : [$row[2]] as $position => $title) {
                $weight = $position === 0 ? 1.0 : 0.97;
                $whole = TitleText::compact($title);
                $titleBare = TitleText::compact(TitleText::withoutArticle($title));
                if ($whole === $compact || $titleBare === $bare) {
                    $keep($number, $weight, self::EXACT);

                    continue;
                }
                if (str_starts_with($whole, $compact)) {
                    // "home a" should favour Home Alone over Home Again and Again Forever.
                    $keep($number, $weight * (self::BEGINNING + 0.05 * ($length / max(1, strlen($whole)))), self::PREFIX);

                    continue;
                }
                if (str_starts_with($titleBare, $bare)) {
                    $keep($number, $weight * 0.9, self::PREFIX);

                    continue;
                }
                if ($sound !== '' && $bare[0] === $titleBare[0] && abs(strlen($titleBare) - strlen($bare)) <= 3 && metaphone($titleBare) === $sound) {
                    $keep($number, $weight * 0.8, self::CLOSE);
                }
                if ($slack === 0 || abs(strlen($titleBare) - strlen($bare)) > $slack) {
                    // Too different in length for the whole title; its beginning may still match.
                    if ($slack > 0 && strlen($titleBare) > strlen($bare)) {
                        $distance = self::distance($bare, substr($titleBare, 0, strlen($bare)), $slack);
                        if ($distance <= $slack) {
                            $keep($number, $weight * (0.9 - 0.42 * $distance / $length * 1.6), self::CLOSE);
                        }
                    }

                    continue;
                }
                $distance = self::distance($bare, $titleBare, $slack);
                if ($distance <= $slack) {
                    $keep($number, $weight * (0.94 - 0.42 * $distance / $length * 1.6), self::CLOSE);
                }
            }
        }

        // 2. Word by word, in any order.
        $words = array_values(array_unique(explode(' ', $query)));
        $meaningful = array_values(array_diff($words, self::FILLER));
        $words = $meaningful !== [] ? $meaningful : $words;
        $total = array_sum(array_map('strlen', $words));
        $found = [];
        foreach ($words as $word) {
            $perRow = [];
            foreach ($this->similarWords($word) as $candidate => $score) {
                foreach ($this->postings[$candidate] as $number) {
                    $perRow[$number] = max($perRow[$number] ?? 0.0, $score);
                }
            }
            foreach ($perRow as $number => $score) {
                $found[$number][] = [$score, strlen($word) / $total];
            }
        }
        foreach ($found as $number => $parts) {
            $coverage = 0.0;
            $exact = true;
            foreach ($parts as [$score, $share]) {
                $coverage += $score * $share;
                $exact = $exact && $score >= 0.9;
            }
            $complete = count($parts) === count($words);
            // Longer titles dilute a match: "zootopia" is Zootopia before "Zootopia: The Making Of".
            $titleLength = strlen(TitleText::compact($this->rows[$number][2]));
            $score = 0.9 * $coverage * (0.94 + 0.06 * min(1.0, $length / max(1, $titleLength)));
            $keep($number, $complete ? $score : $score * 0.92, $complete && $exact ? self::WORDS : self::CLOSE);
        }

        return $results;
    }

    /** @return array<int|string, float> catalogue words that could be the typed word => likeness */
    private function similarWords(string $word): array
    {
        $length = strlen($word);
        $allowed = $length < 4 ? 0 : ($length < 7 ? 1 : ($length < 10 ? 2 : 3));
        $sound = $length >= 5 && ! ctype_digit($word) ? metaphone($word) : '';
        $matches = [];
        foreach ($this->postings as $candidate => $_) {
            $candidate = (string) $candidate;
            if ($candidate === $word) {
                $matches[$candidate] = 1.0;

                continue;
            }
            $size = strlen($candidate);
            if ($length >= 2 && $size > $length && str_starts_with($candidate, $word)) {
                $matches[$candidate] = 0.9 + 0.08 * ($length / $size);

                continue;
            }
            if ($allowed === 0 || ctype_digit($candidate) || ctype_digit($word)) {
                continue;
            }
            $score = 0.0;
            if (abs($size - $length) <= $allowed) {
                $distance = self::distance($word, $candidate, $allowed);
                if ($distance <= $allowed) {
                    // A wrong first letter is rare; treat it as a weaker match.
                    $score = 0.96 - 0.9 * $distance / max($length, $size) - ($word[0] === $candidate[0] ? 0 : 0.08);
                }
            } elseif ($size > $length && $length >= 5) {
                // Still typing, with a slip: "spidrm" is on its way to "spiderman".
                $distance = min(self::distance($word, substr($candidate, 0, $length), 1), self::distance($word, substr($candidate, 0, $length + 1), 1));
                if ($distance <= 1 && $word[0] === $candidate[0]) {
                    $score = 0.74;
                }
            }
            if ($score < 0.72 && $sound !== '' && $size >= 5 && $word[0] === $candidate[0] && abs($size - $length) <= 3 && metaphone($candidate) === $sound) {
                $score = 0.76;
            }
            if ($score >= 0.6) {
                $matches[$candidate] = $score;
            }
        }

        return $matches;
    }

    /**
     * Edits between two words, counting two swapped neighbours ("jhon") as one.
     * Returns $limit + 1 as soon as the answer cannot be within the limit.
     */
    private static function distance(string $a, string $b, int $limit): int
    {
        $plain = levenshtein($a, $b);
        // A swap costs two plain edits, so nothing beyond twice the limit can qualify.
        if ($plain <= $limit || $plain > $limit * 2) {
            return min($plain, $limit + 1);
        }

        $previous = [];
        $current = range(0, strlen($b));
        for ($i = 1, $n = strlen($a); $i <= $n; $i++) {
            [$before, $previous, $current] = [$previous, $current, [$i]];
            for ($j = 1, $m = strlen($b); $j <= $m; $j++) {
                $cost = $a[$i - 1] === $b[$j - 1] ? 0 : 1;
                $current[$j] = min($previous[$j] + 1, $current[$j - 1] + 1, $previous[$j - 1] + $cost);
                if ($i > 1 && $j > 1 && $a[$i - 1] === $b[$j - 2] && $a[$i - 2] === $b[$j - 1]) {
                    $current[$j] = min($current[$j], $before[$j - 2] + 1);
                }
            }
        }

        return min($current[strlen($b)], $limit + 1);
    }
}
