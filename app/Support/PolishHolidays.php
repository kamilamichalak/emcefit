<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/** Dni ustawowo wolne od pracy w Polsce — do podpowiedzi „święto” przy odwoływaniu zajęć. */
final class PolishHolidays
{
    public static function is(CarbonInterface $day): bool
    {
        return in_array($day->format('m-d'), self::forYear($day->year), true);
    }

    /** @return list<string> daty „m-d” */
    public static function forYear(int $year): array
    {
        $easter = self::easter($year);

        return [
            '01-01', '01-06', '05-01', '05-03', '08-15', '11-01', '11-11', '12-24', '12-25', '12-26',
            $easter->format('m-d'),
            $easter->addDay()->format('m-d'),       // Poniedziałek Wielkanocny
            $easter->addDays(49)->format('m-d'),    // Zielone Świątki
            $easter->addDays(60)->format('m-d'),    // Boże Ciało
        ];
    }

    /** Niedziela Wielkanocna (algorytm Meeusa/Jonesa/Butchera). */
    private static function easter(int $year): CarbonImmutable
    {
        $a = $year % 19;
        $b = intdiv($year, 100);
        $c = $year % 100;
        $d = intdiv($b, 4);
        $e = $b % 4;
        $f = intdiv($b + 8, 25);
        $g = intdiv($b - $f + 1, 3);
        $h = (19 * $a + $b - $d - $g + 15) % 30;
        $i = intdiv($c, 4);
        $k = $c % 4;
        $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $month = intdiv($h + $l - 7 * $m + 114, 31);
        $day = (($h + $l - 7 * $m + 114) % 31) + 1;

        return CarbonImmutable::create($year, $month, $day);
    }
}
