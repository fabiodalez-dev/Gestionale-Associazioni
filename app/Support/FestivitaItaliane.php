<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * Festività nazionali italiane calcolate da regole (#34), senza tabelle da
 * aggiornare a mano. Ogni regola ha un anno di inizio (e, se la festa è
 * stata sospesa, uno di fine): il 4 ottobre (San Francesco d'Assisi e
 * Santa Caterina da Siena) è festivo solo dal 2026, l'Epifania e il 2
 * giugno sono stati sospesi dalla legge 54/1977 e poi ripristinati.
 *
 * La domenica non è una festività di questa classe: un'associazione aperta
 * la domenica resta aperta, una chiusa la domenica lo indica con una
 * chiusura (CalendarioAperture).
 */
final class FestivitaItaliane
{
    /**
     * Festività a data fissa: [mese, giorno, nome, primo anno, ultimo anno].
     *
     * @var list<array{0: int, 1: int, 2: string, 3: int, 4: int|null}>
     */
    private const DATE_FISSE = [
        [1, 1, 'Capodanno', 1900, null],
        [1, 6, 'Epifania', 1900, 1977],
        [1, 6, 'Epifania', 1986, null],
        [4, 25, 'Festa della Liberazione', 1946, null],
        [5, 1, 'Festa del Lavoro', 1946, null],
        [6, 2, 'Festa della Repubblica', 1947, 1976],
        [6, 2, 'Festa della Repubblica', 2001, null],
        [8, 15, 'Ferragosto', 1900, null],
        [10, 4, 'San Francesco d\'Assisi e Santa Caterina da Siena', 2026, null],
        [11, 1, 'Ognissanti', 1900, null],
        [12, 8, 'Immacolata Concezione', 1900, null],
        [12, 25, 'Natale', 1900, null],
        [12, 26, 'Santo Stefano', 1947, null],
    ];

    /** Primo anno del Lunedì dell'Angelo come festa nazionale. */
    private const PASQUETTA_DAL = 1947;

    /**
     * Festività dell'anno, ordinate: data (Y-m-d) => nome.
     *
     * @return array<string, string>
     */
    public static function del(int $anno): array
    {
        $giorni = [];

        foreach (self::DATE_FISSE as [$mese, $giorno, $nome, $dal, $al]) {
            if ($anno >= $dal && ($al === null || $anno <= $al)) {
                $giorni[sprintf('%04d-%02d-%02d', $anno, $mese, $giorno)] = $nome;
            }
        }

        $pasqua = self::pasqua($anno);
        $giorni[$pasqua->toDateString()] = 'Pasqua';
        if ($anno >= self::PASQUETTA_DAL) {
            $giorni[$pasqua->addDay()->toDateString()] = 'Lunedì dell\'Angelo';
        }

        ksort($giorni);

        return $giorni;
    }

    /** Nome della festività di quel giorno (Y-m-d), oppure null. */
    public static function nome(string $giorno): ?string
    {
        return self::del((int) substr($giorno, 0, 4))[$giorno] ?? null;
    }

    /**
     * Domenica di Pasqua (calendario gregoriano): easter_days() se c'è
     * l'estensione calendar, altrimenti l'algoritmo di Gauss nella forma
     * di Meeus/Jones/Butcher. Le due strade danno lo stesso risultato.
     */
    public static function pasqua(int $anno): CarbonImmutable
    {
        if (function_exists('easter_days')) {
            return CarbonImmutable::create($anno, 3, 21)->startOfDay()->addDays(easter_days($anno, CAL_EASTER_ALWAYS_GREGORIAN));
        }

        return self::pasquaMeeus($anno);
    }

    /** Algoritmo di Gauss nella forma anonima gregoriana (Meeus/Jones/Butcher). */
    public static function pasquaMeeus(int $anno): CarbonImmutable
    {
        $a = $anno % 19;
        $b = intdiv($anno, 100);
        $c = $anno % 100;
        $d = intdiv($b, 4);
        $e = $b % 4;
        $f = intdiv($b + 8, 25);
        $g = intdiv($b - $f + 1, 3);
        $h = (19 * $a + $b - $d - $g + 15) % 30;
        $i = intdiv($c, 4);
        $k = $c % 4;
        $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $mese = intdiv($h + $l - 7 * $m + 114, 31);
        $giorno = (($h + $l - 7 * $m + 114) % 31) + 1;

        return CarbonImmutable::create($anno, $mese, $giorno)->startOfDay();
    }
}
