<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Encoder Code 128 (set B) con uscita SVG (issue #65): codici inventario
 * stampati sulle etichette e letti dai lettori USB, senza dipendenze esterne.
 *
 * Struttura del simbolo: zona di quiete, Start B (104), un simbolo per
 * carattere (valore = ASCII - 32), checksum modulo 103 pesato sulla
 * posizione, Stop, zona di quiete. Ogni simbolo è descritto dalla larghezza
 * (in moduli) delle sue 6 barre e spazi alternati, 11 moduli in tutto; lo
 * Stop ha 7 elementi e 13 moduli.
 */
final class Code128
{
    private const START_B = 104;

    private const STOP = 106;

    /** Moduli di zona di quiete a sinistra e a destra (minimo 10 per lo standard). */
    private const QUIETE = 10;

    /**
     * Larghezze barra/spazio dei simboli 0-106 (tabella standard ISO/IEC 15417).
     */
    public const PATTERN = [
        '212222', '222122', '222221', '121223', '121322', '131222', '122213', '122312', '132212', '221213',
        '221312', '231212', '112232', '122132', '122231', '113222', '123122', '123221', '223211', '221132',
        '221231', '213212', '223112', '312131', '311222', '321122', '321221', '312212', '322112', '322211',
        '212123', '212321', '232121', '111323', '131123', '131321', '112313', '132113', '132311', '211313',
        '231113', '231311', '112133', '112331', '132131', '113123', '113321', '133121', '313121', '211331',
        '231131', '213113', '213311', '213131', '311123', '311321', '331121', '312113', '312311', '332111',
        '314111', '221411', '431111', '111224', '111422', '121124', '121421', '141122', '141221', '112214',
        '112412', '122114', '122411', '142112', '142211', '241211', '221114', '413111', '241112', '134111',
        '111242', '121142', '121241', '114212', '124112', '124211', '411212', '421112', '421211', '212141',
        '214121', '412121', '111143', '111341', '131141', '114113', '114311', '411113', '411311', '113141',
        '114131', '311141', '411131', '211412', '211214', '211232', '2331112',
    ];

    /**
     * Valori dei simboli del testo, con Start B in testa e checksum in coda
     * (Stop escluso).
     *
     * @return list<int>
     */
    public static function simboli(string $testo): array
    {
        if ($testo === '' || preg_match('/^[\x20-\x7E]+$/', $testo) !== 1) {
            throw new InvalidArgumentException('Code 128-B accetta solo caratteri ASCII stampabili.');
        }

        $simboli = [self::START_B];
        $somma = self::START_B;
        foreach (str_split($testo) as $posizione => $carattere) {
            $valore = ord($carattere) - 32;
            $simboli[] = $valore;
            $somma += $valore * ($posizione + 1);
        }
        $simboli[] = $somma % 103;

        return $simboli;
    }

    /**
     * Sequenza dei moduli: true = barra, false = spazio (zone di quiete incluse).
     *
     * @return list<bool>
     */
    public static function moduli(string $testo): array
    {
        $moduli = array_fill(0, self::QUIETE, false);

        foreach ([...self::simboli($testo), self::STOP] as $simbolo) {
            foreach (str_split(self::PATTERN[$simbolo]) as $indice => $larghezza) {
                // Il primo elemento di ogni simbolo è una barra, poi si alterna
                array_push($moduli, ...array_fill(0, (int) $larghezza, $indice % 2 === 0));
            }
        }

        return [...$moduli, ...array_fill(0, self::QUIETE, false)];
    }

    /**
     * SVG del codice a barre: una barra (rettangolo) per ogni tratto nero
     * continuo, larghezza in moduli; viewBox in moduli, dimensioni esterne
     * libere (es. "100%" o "40mm").
     */
    public static function svg(string $testo, string $larghezza = '100%', string $altezza = '100%'): string
    {
        $moduli = self::moduli($testo);
        $totale = count($moduli);
        $altezzaModuli = 40;

        $barre = '';
        $inizio = null;
        foreach ([...$moduli, false] as $x => $nero) {
            if ($nero && $inizio === null) {
                $inizio = $x;
            } elseif (! $nero && $inizio !== null) {
                $barre .= '<rect x="'.$inizio.'" y="0" width="'.($x - $inizio).'" height="'.$altezzaModuli.'"/>';
                $inizio = null;
            }
        }

        return '<svg xmlns="http://www.w3.org/2000/svg" width="'.e($larghezza).'" height="'.e($altezza).'"'
            .' viewBox="0 0 '.$totale.' '.$altezzaModuli.'" preserveAspectRatio="none" shape-rendering="crispEdges">'
            .'<rect x="0" y="0" width="'.$totale.'" height="'.$altezzaModuli.'" fill="#fff"/>'
            .'<g fill="#000">'.$barre.'</g></svg>';
    }
}
