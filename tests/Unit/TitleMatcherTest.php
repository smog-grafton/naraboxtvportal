<?php

namespace Tests\Unit;

use App\Services\Search\TitleMatcher;
use App\Services\Search\TitleText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TitleMatcherTest extends TestCase
{
    private const CATALOGUE = [
        [1, 'Zootopia - VJ Uncle T', '', 'VJ Uncle T', 9],
        [2, 'Zootopia 2 - VJ Mosco', '', 'VJ Mosco', 12],
        [3, 'Zootopia - VJ Junior', '', 'VJ Junior', 3],
        [4, 'Spider-Man: No Way Home', '', 'VJ Junior', 11],
        [5, 'Avengers: Endgame', '', 'VJ Emmy', 11],
        [6, 'Home Alone', '', 'VJ Jingo', 7],
        [7, 'Home Again', '', 'VJ Jingo', 7],
        [8, 'The Town - VJ Junior', '', 'VJ Junior', 14],
        [9, 'Money Heist', 'La Casa de Papel', 'VJ Ice P', 10],
        [10, 'Fast & Furious 7', '', 'VJ Junior', 10],
        [11, 'Rocky II', '', 'VJ Emmy', 4],
        [12, 'Junior', '', 'VJ Mark', 1],
        [13, 'The Reader', '', 'VJ Mark', 13],
        [14, 'John Wick', '', 'VJ Junior', 13],
        [15, 'Prison Break - VJ Junior - Complete', '', 'VJ Junior', 13],
        [16, 'It', '', 'VJ Emmy', 2],
        [17, 'Nocturne - VJ Junior', '', 'VJ Junior', 15],
        [18, 'Superman', '', 'VJ Junior', 15],
    ];

    /** @return list<int> */
    private function find(string $query): array
    {
        $rows = array_map(static fn (array $row): array => [
            'movie', $row[0], TitleText::title($row[1]), TitleText::title($row[2]), TitleText::vj($row[3]), (float) $row[4],
        ], self::CATALOGUE);

        return array_column((new TitleMatcher($rows))->match($query), 'id');
    }

    /** @return array<string, array{0: string, 1: int}> */
    public static function searches(): array
    {
        return [
            'exact' => ['Home Alone', 6],
            'missing letter' => ['zotopia', 1],
            'missing letter and sequel' => ['zotopia 2', 2],
            'missing vowel' => ['spidrman', 4],
            'spaced' => ['spider man', 4],
            'joined' => ['spiderman', 4],
            'joined, more words' => ['spiderman no way home', 4],
            'dropped letter' => ['avngers', 5],
            'swapped letters' => ['avegners', 5],
            'unfinished last word' => ['home alon', 6],
            'swapped, short name' => ['jhon wick', 14],
            'sounds alike' => ['jon wik', 14],
            'words out of order' => ['endgame avengers', 5],
            'original title' => ['la casa de papel', 9],
            'and for ampersand' => ['fast and furious 7', 10],
            'numeral' => ['rocky 2', 11],
            'without article' => ['town', 8],
            'two letters' => ['it', 16],
            'vj in front' => ['vj junior zootopia', 3],
            'vj without the word vj' => ['junior zootopia', 3],
            'vj at the end, misspelt title' => ['zotopia by vj junior', 3],
            'vj misspelt' => ['zootopia vj juniour', 3],
            'a film named like a vj' => ['junior', 12],
            'suffix after the vj' => ['prison brake', 15],
        ];
    }

    #[DataProvider('searches')]
    public function test_it_finds_the_title_that_was_meant(string $query, int $expected): void
    {
        $this->assertSame($expected, $this->find($query)[0] ?? null);
    }

    public function test_it_stays_quiet_when_nothing_is_close(): void
    {
        $this->assertSame([], $this->find('qqqqxxz'));
        $this->assertSame([], $this->find('documentary about volcanoes'));
        $this->assertSame([], $this->find('?'));
        $this->assertSame([], $this->find(''));
    }

    public function test_an_unrelated_title_by_the_same_vj_is_not_a_match(): void
    {
        $this->assertNotContains(17, $this->find('vj junior zootopia'));
    }

    public function test_a_superhero_search_does_not_bring_back_other_heroes(): void
    {
        $this->assertNotContains(18, $this->find('spiderman'));
    }

    public function test_it_is_quick_on_a_large_catalogue(): void
    {
        mt_srand(7);
        $syllables = ['ka', 'ro', 'mi', 'ten', 'sha', 'dow', 'ber', 'lin', 'fa', 'st', 'mor', 'ga', 'nu', 'vel', 'ci', 'ty', 'bra', 've', 'lo', 'ng'];
        $word = static fn (): string => implode('', array_map(static fn () => $syllables[mt_rand(0, 19)], range(1, mt_rand(2, 4))));
        $rows = [];
        for ($id = 1; $id <= 5000; $id++) {
            $rows[] = ['movie', $id, implode(' ', array_map(static fn () => $word(), range(1, mt_rand(1, 4)))), '', 'junior', 1.0];
        }
        $rows[] = ['movie', 5001, 'zootopia', '', 'junior', 1.0];

        // Processor time, not the clock: a busy machine must not fail this.
        $spent = static function (): float {
            $usage = getrusage();

            return $usage['ru_utime.tv_sec'] * 1000 + $usage['ru_utime.tv_usec'] / 1000;
        };
        $started = $spent();
        $hits = (new TitleMatcher($rows))->match('junior zotopia');
        $milliseconds = $spent() - $started;

        $this->assertSame(5001, $hits[0]['id']);
        fwrite(STDERR, sprintf("\n5,000 titles: %.0f ms\n", $milliseconds));
        $this->assertLessThan(400, $milliseconds);
    }
}
