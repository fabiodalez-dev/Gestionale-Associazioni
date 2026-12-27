<?php

namespace App\Services\Tessere\Disegno;

use Dompdf\Dompdf;
use Dompdf\FontMetrics;

/**
 * Dal disegno ai pezzi da stampare: per ogni elemento posizione, misure e, per
 * i testi, righe e carattere già calcolati. La vista non decide niente e
 * l'editor (disegno-tessera.js) rifà gli stessi conti con lo stesso font:
 * chi cambia una regola qui la cambia anche lì.
 *
 * @phpstan-import-type Disegno from DisegnoTessera
 * @phpstan-import-type Lato from DisegnoTessera
 *
 * @phpstan-type Risorse array{valori: array<string, string>, qr: string, logo: string|null, foto: string|null, segnaposto?: bool}
 * @phpstan-type Pezzo array<string, string|float|bool>
 */
class ImpaginaTessera
{
    private const MM_PER_PUNTO = 25.4 / 72;

    /** Interlinea dei testi, in em. */
    public const INTERLINEA = 1.2;

    /** Sotto questa misura il testo non si riduce più: si taglia con i puntini. */
    public const PUNTI_MINIMI = 4.0;

    /**
     * dompdf scrive il DejaVu 0,283 em più in basso di un browser con la stessa
     * interlinea (1,229 em contro 0,946 dal bordo alto): qui si toglie la differenza.
     */
    private const CORREZIONE_ALTO = 0.283;

    private ?FontMetrics $metrica = null;

    /** @var array<string, array{0: int, 1: int}|null> */
    private array $dimensioni = [];

    /**
     * @param  Disegno  $disegno
     * @param  array<string, string>  $sfondi  nome => file sul disco
     * @param  Risorse  $risorse
     * @param  float  $larghezza  larghezza del biglietto in mm (85 sull'A4, 85,6 sulla CR80)
     * @return array{fronte: array{colore: string, pezzi: list<Pezzo>}, retro: array{colore: string, pezzi: list<Pezzo>}|null}
     */
    public function impagina(array $disegno, array $sfondi, array $risorse, float $larghezza = DisegnoTessera::LARGHEZZA, float $altezza = DisegnoTessera::ALTEZZA): array
    {
        return [
            'fronte' => $this->lato($disegno['fronte'], $sfondi, $risorse, $larghezza, $altezza),
            'retro' => $disegno['retro'] === null ? null : $this->lato($disegno['retro'], $sfondi, $risorse, $larghezza, $altezza),
        ];
    }

    /**
     * @param  Lato  $lato
     * @param  array<string, string>  $sfondi
     * @param  Risorse  $risorse
     * @return array{colore: string, pezzi: list<Pezzo>}
     */
    private function lato(array $lato, array $sfondi, array $risorse, float $larghezza, float $altezza): array
    {
        $dx = ($larghezza - DisegnoTessera::LARGHEZZA) / 2;
        $dy = ($altezza - DisegnoTessera::ALTEZZA) / 2;
        $pezzi = [];

        $sfondo = $sfondi[$lato['immagine'] ?? ''] ?? null;
        if ($sfondo !== null) {
            // Il biglietto dell'A4 è un po' più alto: lo sfondo cresce quanto
            // basta per coprirlo, senza deformarsi, e ai lati si taglia 1 mm
            $scala = max($larghezza / DisegnoTessera::LARGHEZZA, $altezza / DisegnoTessera::ALTEZZA);
            $w = DisegnoTessera::LARGHEZZA * $scala;
            $h = DisegnoTessera::ALTEZZA * $scala;
            $pezzi[] = $this->immagine($sfondo, ($larghezza - $w) / 2, ($altezza - $h) / 2, $w, $h, riempi: true);
        }

        foreach ($lato['elementi'] as $elemento) {
            $x = (float) $elemento['x'] + $dx;
            $y = (float) $elemento['y'] + $dy;
            $w = (float) $elemento['w'];
            array_push($pezzi, ...match ($elemento['tipo']) {
                'forma' => [$this->forma($x, $y, $w, (float) $elemento['h'], (string) $elemento['colore'])],
                'qr' => [$this->immagine($risorse['qr'], $x, $y, $w, $w, riempi: false)],
                'logo' => $risorse['logo'] === null ? [] : [$this->immagine($risorse['logo'], $x, $y, $w, (float) $elemento['h'], riempi: false)],
                'foto' => $this->foto($risorse, $x, $y, $w, (float) $elemento['h']),
                default => $this->testo($elemento, $risorse['valori'], $x, $y, $w),
            });
        }

        return ['colore' => $lato['colore'], 'pezzi' => array_values(array_filter($pezzi))];
    }

    /**
     * @param  Risorse  $risorse
     * @return list<Pezzo|null>
     */
    private function foto(array $risorse, float $x, float $y, float $w, float $h): array
    {
        if ($risorse['foto'] !== null) {
            return [$this->immagine($risorse['foto'], $x, $y, $w, $h, riempi: true)];
        }

        // Solo nell'anteprima: si vede dove andrà la foto
        return ($risorse['segnaposto'] ?? false) ? [$this->forma($x, $y, $w, $h, '#c3c9d1')] : [];
    }

    /** @return Pezzo */
    private function forma(float $x, float $y, float $w, float $h, string $colore): array
    {
        return ['tipo' => 'forma', 'x' => $x, 'y' => $y, 'w' => $w, 'h' => $h, 'colore' => $colore];
    }

    /**
     * Immagine centrata nel suo riquadro: lo riempie tagliando il resto, oppure
     * ci sta tutta dentro. Null se il file non si legge.
     *
     * @return Pezzo|null
     */
    private function immagine(string $file, float $x, float $y, float $w, float $h, bool $riempi): ?array
    {
        $misure = $this->dimensioni($file);
        if ($misure === null) {
            return null;
        }
        [$larga, $alta] = $misure;
        $scala = $riempi ? max($w / $larga, $h / $alta) : min($w / $larga, $h / $alta);
        $iw = $larga * $scala;
        $ih = $alta * $scala;

        return [
            'tipo' => 'immagine', 'src' => $this->src($file), 'x' => $x, 'y' => $y, 'w' => $w, 'h' => $h,
            'ix' => ($w - $iw) / 2, 'iy' => ($h - $ih) / 2, 'iw' => $iw, 'ih' => $ih,
        ];
    }

    /** @return array{0: int, 1: int}|null */
    private function dimensioni(string $file): ?array
    {
        // Il QR è già un'immagine quadrata in memoria
        if (str_starts_with($file, 'data:')) {
            return [1, 1];
        }
        if (! array_key_exists($file, $this->dimensioni)) {
            $info = is_file($file) ? @getimagesize($file) : false;
            $this->dimensioni[$file] = $info !== false && $info[0] > 0 && $info[1] > 0 ? [$info[0], $info[1]] : null;
        }

        return $this->dimensioni[$file];
    }

    /**
     * dompdf tiene in memoria una volta sola un file indicato con il percorso,
     * e una copia per tessera se arriva in base64. Fuori dalla cartella
     * dell'applicazione però non legge: lì resta il base64.
     */
    private function src(string $file): string
    {
        if (str_starts_with($file, 'data:')) {
            return $file;
        }
        $reale = (string) realpath($file);
        if (str_starts_with($reale, realpath(base_path()).DIRECTORY_SEPARATOR)) {
            return $reale;
        }

        return 'data:'.(mime_content_type($file) ?: 'image/jpeg').';base64,'.base64_encode((string) file_get_contents($file));
    }

    /**
     * Un dato sta sempre su una riga e si rimpicciolisce se è lungo; il testo
     * libero va a capo nella larghezza data.
     *
     * @param  array<string, string|float|bool>  $elemento
     * @param  array<string, string>  $valori
     * @return list<Pezzo>
     */
    private function testo(array $elemento, array $valori, float $x, float $y, float $w): array
    {
        $grassetto = (bool) $elemento['grassetto'];
        $punti = (float) $elemento['dimensione'];
        // Prima delle misure: in maiuscolo il testo è più largo. I disegni salvati prima non hanno la voce
        $maiuscolo = (bool) ($elemento['maiuscolo'] ?? false);
        $pronta = fn (string $testo): string => $maiuscolo ? mb_strtoupper($this->unaRiga($testo), 'UTF-8') : $this->unaRiga($testo);
        if ($elemento['tipo'] === 'campo') {
            $valore = $this->unaRiga($valori[$elemento['campo']] ?? '');
            $righe = $valore === '' ? [] : [$pronta($elemento['prefisso'].' '.$valore)];
            foreach ($righe as $riga) {
                $punti = $this->puntiPer($riga, $punti, $w, $grassetto);
            }
        } else {
            $paragrafi = array_map($pronta, explode("\n", (string) $elemento['testo']));
            foreach (explode(' ', implode(' ', $paragrafi)) as $parola) {
                $punti = $this->puntiPer($parola, $punti, $w, $grassetto);
            }
            $righe = [];
            foreach ($paragrafi as $paragrafo) {
                array_push($righe, ...$this->aCapo($paragrafo, $punti, $w, $grassetto));
            }
        }

        $alta = $punti * self::INTERLINEA * self::MM_PER_PUNTO;
        $pezzi = [];
        foreach ($righe as $i => $riga) {
            if ($riga === '') {
                continue;
            }
            $pezzi[] = [
                'tipo' => 'testo', 'testo' => $this->taglia($riga, $punti, $w, $grassetto), 'x' => $x, 'w' => $w, 'h' => $alta,
                'y' => $y + $i * $alta - self::CORREZIONE_ALTO * $punti * self::MM_PER_PUNTO,
                'punti' => $punti, 'colore' => (string) $elemento['colore'], 'grassetto' => $grassetto, 'allinea' => (string) $elemento['allinea'],
            ];
        }

        return $pezzi;
    }

    private function unaRiga(string $testo): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $testo));
    }

    /** Dimensione con cui il testo sta nella larghezza, mai sopra quella scelta. A decimi: dompdf arrotonda lì. */
    private function puntiPer(string $testo, float $punti, float $w, bool $grassetto): float
    {
        $larga = $this->larghezza($testo, $punti, $grassetto);

        return $larga <= $w ? $punti : max(self::PUNTI_MINIMI, floor($punti * $w / $larga * 10) / 10);
    }

    /** @return list<string> */
    private function aCapo(string $testo, float $punti, float $w, bool $grassetto): array
    {
        $righe = [];
        $riga = '';
        foreach (explode(' ', $testo) as $parola) {
            $prova = $riga === '' ? $parola : $riga.' '.$parola;
            if ($riga !== '' && $this->larghezza($prova, $punti, $grassetto) > $w) {
                $righe[] = $riga;
                $riga = $parola;
            } else {
                $riga = $prova;
            }
        }
        $righe[] = $riga;

        return $righe;
    }

    private function taglia(string $testo, float $punti, float $w, bool $grassetto): string
    {
        if ($this->larghezza($testo, $punti, $grassetto) <= $w) {
            return $testo;
        }
        while ($testo !== '' && $this->larghezza($testo.'…', $punti, $grassetto) > $w) {
            $testo = mb_substr($testo, 0, -1);
        }

        return rtrim($testo).'…';
    }

    /** Larghezza in mm con il font della stampa. */
    private function larghezza(string $testo, float $punti, bool $grassetto): float
    {
        if ($this->metrica === null) {
            /** @var Dompdf $dompdf */
            $dompdf = app('dompdf');
            $this->metrica = $dompdf->getFontMetrics();
        }
        $font = (string) $this->metrica->getFont('DejaVu Sans', $grassetto ? 'bold' : 'normal');

        return $this->metrica->getTextWidth($testo, $font, 100) / 100 * $punti * self::MM_PER_PUNTO;
    }
}
