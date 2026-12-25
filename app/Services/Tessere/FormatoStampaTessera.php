<?php

namespace App\Services\Tessere;

use App\Services\Tessere\Disegno\DisegnoTessera;

/**
 * Formato di stampa del PDF tessere (issue #47).
 *
 * - A4: il layout storico, una tessera per pagina A4 verticale (default);
 * - CR80: una card per pagina, carta 85,6 × 53,98 mm (ISO/IEC 7810 ID-1),
 *   per le stampanti di badge in PVC;
 * - A4_10: foglio A4 verticale con 10 biglietti 85 × 55 mm (2 × 5), il
 *   formato dei fogli prefustellati da biglietti da visita, con le linee
 *   di taglio tratteggiate.
 */
enum FormatoStampaTessera: string
{
    case A4 = 'a4';

    case CR80 = 'cr80';

    case A4_10 = 'a4-10';

    /** 85,6 × 53,98 mm in punti tipografici (1 pt = 1/72 in). */
    public const CR80_LARGHEZZA_PT = 242.65;

    public const CR80_ALTEZZA_PT = 153.01;

    /** Layout del foglio A4 da 10 biglietti, in mm. */
    public const A4_10_CARD_LARGHEZZA_MM = 85;

    public const A4_10_CARD_ALTEZZA_MM = 55;

    public const A4_10_MARGINE_SINISTRO_MM = 15;

    public const A4_10_MARGINE_SUPERIORE_MM = 11;

    public const A4_10_SPAZIO_COLONNE_MM = 10;

    public const A4_10_CARD_PER_PAGINA = 10;

    /** Formato dalla query string; null o vuoto → il default (A4). */
    public static function daValore(?string $valore): self
    {
        return self::tryFrom((string) $valore) ?? self::A4;
    }

    public function etichetta(): string
    {
        return match ($this) {
            self::A4 => 'A4 (una per pagina)',
            self::CR80 => 'Card CR80 (85,6 × 54 mm)',
            self::A4_10 => 'A4 da 10 biglietti',
        };
    }

    /**
     * Voci del menu di stampa: valore => etichetta.
     *
     * @return array<string, string>
     */
    public static function opzioni(): array
    {
        $opzioni = [];
        foreach (self::cases() as $formato) {
            $opzioni[$formato->value] = $formato->etichetta();
        }

        return $opzioni;
    }

    /**
     * Geometria della pagina per le viste, in mm. Per l'A4 da 10: dimensioni
     * delle card, posizione (left/top) di ciascuna delle 10 card nel foglio
     * e coordinate delle linee di taglio per le crocini. Vuota negli altri formati.
     *
     * @return array{card_per_pagina?: int, larghezza?: int, altezza?: int, posizioni?: list<array{left: int, top: int}>, tagli_x?: list<int>, tagli_y?: list<int>}
     */
    public function layout(): array
    {
        if ($this !== self::A4_10) {
            return [];
        }

        $w = self::A4_10_CARD_LARGHEZZA_MM;
        $h = self::A4_10_CARD_ALTEZZA_MM;
        $sx = self::A4_10_MARGINE_SINISTRO_MM;
        $sy = self::A4_10_MARGINE_SUPERIORE_MM;
        $gap = self::A4_10_SPAZIO_COLONNE_MM;

        $posizioni = [];
        for ($i = 0; $i < self::A4_10_CARD_PER_PAGINA; $i++) {
            $posizioni[] = ['left' => $sx + ($i % 2) * ($w + $gap), 'top' => $sy + intdiv($i, 2) * $h];
        }

        return [
            'card_per_pagina' => self::A4_10_CARD_PER_PAGINA,
            'larghezza' => $w,
            'altezza' => $h,
            'posizioni' => $posizioni,
            'tagli_x' => [$sx, $sx + $w, $sx + $w + $gap, $sx + 2 * $w + $gap],
            'tagli_y' => array_map(fn (int $r) => $sy + $r * $h, range(0, intdiv(self::A4_10_CARD_PER_PAGINA, 2))),
        ];
    }

    /**
     * Larghezza e altezza di una card in mm: il biglietto dell'A4 ha misure
     * un po' diverse dalla CR80, su cui si disegna la tessera (issue #209).
     *
     * @return array{0: float, 1: float}
     */
    public function misureCard(): array
    {
        return $this === self::A4_10
            ? [self::A4_10_CARD_LARGHEZZA_MM, self::A4_10_CARD_ALTEZZA_MM]
            : [DisegnoTessera::LARGHEZZA, DisegnoTessera::ALTEZZA];
    }

    /**
     * Carta per dompdf: nome del formato oppure [x0, y0, larghezza, altezza] in pt.
     *
     * @return string|array{0: float|int, 1: float|int, 2: float|int, 3: float|int}
     */
    public function carta(): string|array
    {
        return match ($this) {
            self::A4, self::A4_10 => 'a4',
            self::CR80 => [0, 0, self::CR80_LARGHEZZA_PT, self::CR80_ALTEZZA_PT],
        };
    }

    public function orientamento(): string
    {
        return 'portrait';
    }

    /** Stile del logo (LogoAssociazione::imgPdf): ridotto sulle card piccole. */
    public function stileLogo(): string
    {
        return $this === self::A4 ? 'height:48px; width:auto;' : 'height:7mm; width:auto;';
    }

    /** Vista del PDF singolo. */
    public function vistaSingola(): string
    {
        return match ($this) {
            self::A4 => 'tessere.pdf',
            self::CR80 => 'tessere.pdf-cr80',
            self::A4_10 => 'tessere.pdf-a4-10',
        };
    }

    /** Vista della stampa massiva. */
    public function vistaMassiva(): string
    {
        return match ($this) {
            self::A4 => 'rinnovi.stampa-massiva-pdf',
            self::CR80 => 'tessere.pdf-cr80',
            self::A4_10 => 'tessere.pdf-a4-10',
        };
    }
}
