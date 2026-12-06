<?php

namespace App\Services\Eventi;

use App\Models\Evento;
use App\Services\Struttura\LogoAssociazione;
use GdImage;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Immagine di anteprima social (Open Graph, 1200x630) di un evento del
 * mini-sito: tela nel colore primario dell'associazione, logo e testo.
 *
 * Il file è in cache sul disco public (og/eventi/{id}-{chiave}.png): la
 * chiave è l'hash dei dati che finiscono nell'immagine, quindi cambia da
 * sola quando cambia uno di essi e le versioni precedenti vengono cancellate.
 */
class ImmagineSocialEvento
{
    public const LARGHEZZA = 1200;

    public const ALTEZZA = 630;

    private const CARTELLA = 'og/eventi';

    private const MARGINE = 80;

    private const MAX_RIGHE_TITOLO = 3;

    /** Corpi del titolo (punti GD a 96 dpi) provati in ordine: si scende finché il testo non entra. */
    private const DIMENSIONI_TITOLO = [48, 42, 36, 32];

    public function __construct(private readonly LogoAssociazione $logo) {}

    /**
     * Vero se il server può generare l'immagine: GD con FreeType e i font
     * DejaVu di dompdf. Senza, il mini-sito ripiega sull'immagine
     * predefinita (logo dell'associazione) invece di rispondere 500.
     */
    public function disponibile(): bool
    {
        foreach (['imagecreatetruecolor', 'imagettftext', 'imagettfbbox', 'imagepng'] as $funzione) {
            if (! function_exists($funzione)) {
                return false;
            }
        }

        return is_file($this->font(true)) && is_file($this->font(false));
    }

    /** Hash dei dati che compaiono nell'immagine (anche ETag della risposta). */
    public function chiave(Evento $evento): string
    {
        $associazione = $evento->associazione;
        $media = $associazione->getFirstMedia(LogoAssociazione::COLLEZIONE);

        $dati = [
            (string) $evento->titolo,
            $evento->data_evento->toIso8601String(),
            (string) $evento->luogo,
            (string) $associazione->nome,
            $associazione->moduli()->colore_primario,
            $media !== null
                ? $media->id.'@'.$media->updated_at?->getTimestamp()
                : (string) $associazione->logo_url,
        ];

        return substr(hash('sha256', (string) json_encode($dati)), 0, 20);
    }

    /** Percorso relativo al disco public del file per la chiave attuale. */
    public function percorsoRelativo(Evento $evento): string
    {
        return self::CARTELLA.'/'.$evento->id.'-'.$this->chiave($evento).'.png';
    }

    /**
     * File locale dell'immagine: lo genera se manca e cancella le versioni
     * precedenti dello stesso evento.
     */
    public function percorso(Evento $evento): string
    {
        $disco = Storage::disk('public');
        $relativo = $this->percorsoRelativo($evento);

        if (! $disco->exists($relativo)) {
            $disco->put($relativo, $this->genera($evento));

            foreach ($disco->files(self::CARTELLA) as $file) {
                if ($file !== $relativo && str_starts_with(basename($file), $evento->id.'-')) {
                    $disco->delete($file);
                }
            }
        }

        return $disco->path($relativo);
    }

    /** PNG 1200x630 dell'evento. */
    public function genera(Evento $evento): string
    {
        $associazione = $evento->associazione;
        $moduli = $associazione->moduli();

        $tela = imagecreatetruecolor(self::LARGHEZZA, self::ALTEZZA);
        if ($tela === false) {
            throw new RuntimeException('Impossibile creare la tela GD.');
        }

        [$r, $g, $b] = $this->rgb($moduli->colore_primario);
        [$tr, $tg, $tb] = $this->rgb($moduli->coloreTesto());

        $sfondo = (int) imagecolorallocate($tela, $r, $g, $b);
        $testo = (int) imagecolorallocate($tela, $tr, $tg, $tb);
        $tenue = (int) imagecolorallocatealpha($tela, $tr, $tg, $tb, 40);
        imagefilledrectangle($tela, 0, 0, self::LARGHEZZA, self::ALTEZZA, $sfondo);

        $y = self::MARGINE;
        $altezzaLogo = $this->disegnaLogo($tela, $this->logo->percorso($associazione, 'miniatura'), self::MARGINE, $y);

        $x = self::MARGINE;
        if ($altezzaLogo > 0) {
            $y += $altezzaLogo + 40;
        } else {
            $y += 40;
        }

        // Titolo: fino a 3 righe, corpo ridotto se serve
        [$dimensione, $righe] = $this->impaginaTitolo((string) $evento->titolo);
        $interlinea = (int) round($dimensione * 1.55);
        foreach ($righe as $riga) {
            $y += $interlinea;
            imagettftext($tela, $dimensione, 0, $x, $y, $testo, $this->font(true), $riga);
        }

        // Data e luogo
        $dettagli = [$evento->data_evento->locale('it')->translatedFormat('l j F Y, \o\r\e H:i')];
        if (filled($evento->luogo)) {
            $dettagli[] = (string) $evento->luogo;
        }
        $y += 30;
        foreach ($dettagli as $dettaglio) {
            $riga = $this->aCapo($dettaglio, 24, self::LARGHEZZA - 2 * self::MARGINE, 1, false)[0] ?? '';
            $y += 44;
            if ($y > self::ALTEZZA - 80) {
                break;
            }
            imagettftext($tela, 24, 0, $x, $y, $tenue, $this->font(false), $riga);
        }

        // Nome dell'associazione in basso
        $nome = $this->aCapo((string) $associazione->nome, 22, self::LARGHEZZA - 2 * self::MARGINE, 1, false)[0] ?? '';
        imagettftext($tela, 22, 0, $x, self::ALTEZZA - 50, $testo, $this->font(true), $nome);

        ob_start();
        imagepng($tela, null, 6);
        $png = (string) ob_get_clean();
        imagedestroy($tela);

        return $png;
    }

    /**
     * Corpo e righe del titolo: il corpo più grande per cui il testo entra
     * in 3 righe; se non entra nemmeno col più piccolo, ellissi sull'ultima.
     *
     * @return array{0: int, 1: list<string>}
     */
    public function impaginaTitolo(string $titolo): array
    {
        $larghezza = self::LARGHEZZA - 2 * self::MARGINE;

        foreach (self::DIMENSIONI_TITOLO as $dimensione) {
            $righe = $this->aCapo($titolo, $dimensione, $larghezza, PHP_INT_MAX, true);
            if (count($righe) <= self::MAX_RIGHE_TITOLO) {
                return [$dimensione, $righe];
            }
        }

        $dimensione = self::DIMENSIONI_TITOLO[array_key_last(self::DIMENSIONI_TITOLO)];

        return [$dimensione, $this->aCapo($titolo, $dimensione, $larghezza, self::MAX_RIGHE_TITOLO, true)];
    }

    /**
     * A capo per parole misurando il testo col font: al massimo $maxRighe
     * righe, con ellissi sull'ultima se il testo non entra. Una parola più
     * larga della riga viene spezzata per caratteri (multibyte).
     *
     * @return list<string>
     */
    public function aCapo(string $testo, int $dimensione, int $larghezza, int $maxRighe = self::MAX_RIGHE_TITOLO, bool $grassetto = true): array
    {
        $testo = trim((string) preg_replace('/\s+/u', ' ', $testo));
        if ($testo === '' || $maxRighe < 1) {
            return [];
        }

        $font = $this->font($grassetto);
        $parole = [];
        foreach (explode(' ', $testo) as $parola) {
            array_push($parole, ...$this->spezzaParola($parola, $dimensione, $larghezza, $font));
        }

        $righe = [];
        $corrente = '';
        foreach ($parole as $parola) {
            $prova = $corrente === '' ? $parola : $corrente.' '.$parola;
            if ($corrente !== '' && $this->larghezzaTesto($prova, $dimensione, $font) > $larghezza) {
                $righe[] = $corrente;
                $corrente = $parola;
            } else {
                $corrente = $prova;
            }
        }
        $righe[] = $corrente;

        if (count($righe) <= $maxRighe) {
            return $righe;
        }

        $righe = array_slice($righe, 0, $maxRighe);
        $ultima = $righe[$maxRighe - 1];
        while (mb_strlen($ultima) > 0 && $this->larghezzaTesto(rtrim($ultima).'…', $dimensione, $font) > $larghezza) {
            $ultima = mb_substr($ultima, 0, -1);
        }
        $righe[$maxRighe - 1] = rtrim($ultima, " \t,.;:-").'…';

        return $righe;
    }

    /**
     * @return list<string>
     */
    private function spezzaParola(string $parola, int $dimensione, int $larghezza, string $font): array
    {
        if ($this->larghezzaTesto($parola, $dimensione, $font) <= $larghezza) {
            return [$parola];
        }

        $pezzi = [];
        $corrente = '';
        foreach (mb_str_split($parola) as $carattere) {
            if ($corrente !== '' && $this->larghezzaTesto($corrente.$carattere, $dimensione, $font) > $larghezza) {
                $pezzi[] = $corrente;
                $corrente = '';
            }
            $corrente .= $carattere;
        }
        if ($corrente !== '') {
            $pezzi[] = $corrente;
        }

        return $pezzi;
    }

    private function larghezzaTesto(string $testo, int $dimensione, string $font): int
    {
        $box = imagettfbbox($dimensione, 0, $font, $testo);

        return $box === false ? PHP_INT_MAX : abs($box[2] - $box[0]);
    }

    /**
     * Disegna il logo (altezza massima 90px, proporzioni mantenute) e ne
     * restituisce l'altezza; 0 se manca o non è leggibile.
     */
    private function disegnaLogo(GdImage $tela, ?string $file, int $x, int $y): int
    {
        if ($file === null || ! is_file($file)) {
            return 0;
        }

        $dati = @file_get_contents($file);
        $logo = $dati === false ? false : @imagecreatefromstring($dati);
        if ($logo === false) {
            return 0;
        }

        $w = imagesx($logo);
        $h = imagesy($logo);
        $altezza = min(90, $h);
        $larghezza = (int) round($w * $altezza / $h);
        if ($larghezza > 400) {
            $larghezza = 400;
            $altezza = (int) round($h * $larghezza / $w);
        }

        imagealphablending($tela, true);
        imagecopyresampled($tela, $logo, $x, $y, 0, 0, $larghezza, $altezza, $w, $h);
        imagedestroy($logo);

        return $altezza;
    }

    private function font(bool $grassetto): string
    {
        return base_path('vendor/dompdf/dompdf/lib/fonts/'.($grassetto ? 'DejaVuSans-Bold.ttf' : 'DejaVuSans.ttf'));
    }

    /**
     * @return array{0: int, 1: int, 2: int}
     */
    private function rgb(string $colore): array
    {
        $hex = ltrim($colore, '#');
        if (preg_match('/^[0-9a-fA-F]{6}$/', $hex) !== 1) {
            $hex = '2563EB';
        }

        return [(int) hexdec(substr($hex, 0, 2)), (int) hexdec(substr($hex, 2, 2)), (int) hexdec(substr($hex, 4, 2))];
    }
}
