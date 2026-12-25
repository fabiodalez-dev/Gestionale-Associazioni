<?php

namespace App\Services\Tessere\Disegno;

use App\Models\TesseraTemplate;
use App\Support\Media\RiduciImmagine;
use GdImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Immagini di sfondo della tessera disegnata: si salva sempre un JPEG nuovo,
 * senza i metadati e i byte del file caricato. Il disegno le indica per nome,
 * mai per percorso: il nome resta lo stesso anche dopo una copia della
 * configurazione o un'importazione.
 */
class SfondoTessera
{
    /** Sotto questa risoluzione la stampa si vede sgranata. */
    public const DPI_CONSIGLIATI = 300;

    /** Immagini per modello, comprese quelle provate e non ancora usate. */
    private const MASSIMO = 12;

    /** Proprietà del file: da quando nessun disegno lo usa. */
    private const INUTILE_DA = 'inutile_da';

    /** Byte per pixel di un'immagine decodificata, con margine. */
    private const BYTE_PER_PIXEL = 5;

    /** @throws ValidationException */
    public function salva(TesseraTemplate $template, UploadedFile $file): Media
    {
        $this->togliInutilizzate($template);
        if ($template->getMedia(TesseraTemplate::COLLEZIONE_SFONDI)->count() >= self::MASSIMO) {
            throw $this->errore('Hai già provato '.self::MASSIMO.' immagini per questo modello. Riprova domani: quelle non usate si cancellano da sole.');
        }

        $percorso = (string) $file->getRealPath();
        $info = @getimagesize($percorso);
        if ($info === false || ! in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) {
            throw $this->errore('Il file non è un\'immagine JPG o PNG leggibile.');
        }
        $limite = ini_parse_quantity((string) ini_get('memory_limit'));
        if (RiduciImmagine::oltreIlLimite($percorso) || ($limite > 0 && memory_get_usage(true) + $info[0] * $info[1] * self::BYTE_PER_PIXEL > $limite)) {
            throw $this->errore('L\'immagine ha troppi pixel per questo server: riducila (bastano 2000 pixel di larghezza) e riprova.');
        }

        // Raddrizza secondo l'EXIF e riduce le immagini enormi
        RiduciImmagine::applica($percorso);
        $jpeg = $this->ricodifica($percorso);
        try {
            return $template->addMedia($jpeg)
                ->usingFileName('sfondo-'.bin2hex(random_bytes(12)).'.jpg')
                ->withCustomProperties([self::INUTILE_DA => now()->toIso8601String()])
                ->toMediaCollection(TesseraTemplate::COLLEZIONE_SFONDI);
        } finally {
            if (is_file($jpeg)) {
                unlink($jpeg);
            }
        }
    }

    /**
     * File sul disco degli sfondi del modello, per nome. Quelli che mancano
     * non ci sono: la tessera si stampa senza sfondo.
     *
     * @return array<string, string>
     */
    public function file(TesseraTemplate $template): array
    {
        $file = [];
        foreach ($template->getMedia(TesseraTemplate::COLLEZIONE_SFONDI) as $media) {
            if (is_file($media->getPath())) {
                $file[$media->file_name] = $media->getPath();
            }
        }

        return $file;
    }

    /** Avviso se l'immagine, portata a tutta la tessera, resta sotto i 300 dpi. */
    public function avviso(string $percorso): ?string
    {
        $info = @getimagesize($percorso);
        if ($info === false) {
            return null;
        }
        $dpi = (int) floor(min($info[0] / DisegnoTessera::LARGHEZZA, $info[1] / DisegnoTessera::ALTEZZA) * 25.4);

        return $dpi >= self::DPI_CONSIGLIATI ? null
            : "L'immagine è di {$info[0]} × {$info[1]} pixel: in stampa vale circa {$dpi} dpi e può vedersi sgranata. Per 300 dpi servono almeno 1011 × 638 pixel.";
    }

    /**
     * Cancella le immagini che nessun disegno usa da più di un giorno. Conta
     * da quando non servono più, non dal caricamento: chi ha appena tolto uno
     * sfondo può tornarci con «Annulla».
     */
    public function togliInutilizzate(TesseraTemplate $template): void
    {
        $usate = [
            ...DisegnoTessera::immagini(DisegnoTessera::leggi($template->disegno)),
            ...DisegnoTessera::immagini(DisegnoTessera::leggi($template->disegno_bozza)),
        ];
        $template->unsetRelation('media');
        foreach ($template->getMedia(TesseraTemplate::COLLEZIONE_SFONDI) as $media) {
            $inutileDa = $media->getCustomProperty(self::INUTILE_DA);
            if (in_array($media->file_name, $usate, true)) {
                if ($inutileDa !== null) {
                    $media->forgetCustomProperty(self::INUTILE_DA)->save();
                }
            } elseif (! is_string($inutileDa)) {
                $media->setCustomProperty(self::INUTILE_DA, now()->toIso8601String())->save();
            } elseif (Carbon::parse($inutileDa)->lt(now()->subDay())) {
                $media->delete();
            }
        }
        $template->unsetRelation('media');
    }

    /** JPEG nuovo su fondo bianco, in un file temporaneo. */
    private function ricodifica(string $percorso): string
    {
        $immagine = @imagecreatefromstring((string) file_get_contents($percorso));
        if (! $immagine instanceof GdImage) {
            throw $this->errore('Il file non è un\'immagine JPG o PNG leggibile.');
        }
        $piena = imagecreatetruecolor(imagesx($immagine), imagesy($immagine));
        imagefill($piena, 0, 0, (int) imagecolorallocate($piena, 255, 255, 255));
        imagecopy($piena, $immagine, 0, 0, 0, 0, imagesx($immagine), imagesy($immagine));
        $destinazione = tempnam(sys_get_temp_dir(), 'sfondo-tessera-');
        if ($destinazione === false || ! imagejpeg($piena, $destinazione, 92)) {
            throw $this->errore('Impossibile salvare l\'immagine. Riprova.');
        }

        return $destinazione;
    }

    private function errore(string $messaggio): ValidationException
    {
        return ValidationException::withMessages(['immagine' => $messaggio]);
    }
}
