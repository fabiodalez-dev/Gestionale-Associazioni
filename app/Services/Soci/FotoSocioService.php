<?php

namespace App\Services\Soci;

use GdImage;

/**
 * Elaborazione della foto del socio prima del salvataggio (issue #48).
 *
 * - raddrizza l'immagine secondo il tag EXIF Orientation (valori 2-8),
 *   così le foto scattate col telefono non escono ruotate;
 * - ritaglia al centro in 4:5 (formato fototessera) e ridimensiona a
 *   480 × 600 px;
 * - ricodifica in JPEG (qualità 85) in un file temporaneo: il file nuovo
 *   non porta con sé nessun metadato dell'originale (EXIF, GPS, ICC...).
 *
 * Prima di decodificare controlla i pixel, perché GD tiene in memoria
 * l'immagine intera (una foto da 48 MP vale ~240 MB): oltre il limite di
 * memoria disponibile la foto viene rifiutata invece di far cadere la richiesta.
 */
class FotoSocioService
{
    public const LARGHEZZA = 480;

    public const ALTEZZA = 600;

    public const QUALITA_JPEG = 85;

    /** Custom property del media: foto già elaborata (soci:rielabora-foto la salta). */
    public const PROPRIETA_ELABORATA = 'elaborata';

    /** Byte per pixel di un'immagine truecolor GD, con margine. */
    private const BYTE_PER_PIXEL = 5;

    /** Tetto assoluto (8000 × 8000 è anche il limite della validazione). */
    public const MAX_PIXEL = 64_000_000;

    /**
     * @param  int|null  $limiteMemoria  byte a disposizione; null = memory_limit di PHP
     */
    public function __construct(private readonly ?int $limiteMemoria = null) {}

    /**
     * Elabora l'immagine in $percorso e restituisce il percorso di un JPEG
     * temporaneo 480 × 600 senza metadati. Chi chiama sposta o cancella il file.
     *
     * @throws FotoNonElaborabileException
     */
    public function elabora(string $percorso): string
    {
        $info = @getimagesize($percorso);
        if ($info === false) {
            throw new FotoNonElaborabileException('Il file non è un\'immagine leggibile.');
        }

        [$larghezza, $altezza, $tipo] = $info;
        $this->verificaMemoria((int) $larghezza, (int) $altezza);

        $immagine = $this->carica($percorso, (int) $tipo);

        if ($tipo === IMAGETYPE_JPEG) {
            $immagine = $this->raddrizza($immagine, $this->orientamento($percorso));
        }

        $finale = $this->ritagliaERidimensiona($immagine);
        imagedestroy($immagine);

        $destinazione = tempnam(sys_get_temp_dir(), 'foto-socio-');
        if ($destinazione === false || ! imagejpeg($finale, $destinazione, self::QUALITA_JPEG)) {
            imagedestroy($finale);
            throw new FotoNonElaborabileException('Impossibile salvare la foto elaborata.');
        }
        imagedestroy($finale);

        return $destinazione;
    }

    private function verificaMemoria(int $larghezza, int $altezza): void
    {
        $pixel = $larghezza * $altezza;
        if ($pixel <= 0 || $pixel > self::MAX_PIXEL) {
            throw new FotoNonElaborabileException('La foto è troppo grande: al massimo 8000 × 8000 pixel.');
        }

        $limite = $this->limiteMemoria();
        if ($limite === null) {
            return;
        }

        // Originale più una copia (rotazione o canvas del ritaglio)
        $necessaria = $pixel * self::BYTE_PER_PIXEL * 2;
        if (memory_get_usage(true) + $necessaria > $limite) {
            throw new FotoNonElaborabileException('La foto ha troppi pixel per essere elaborata su questo server: riducila (ad esempio a 3000 pixel sul lato lungo) e riprova.');
        }
    }

    /** memory_limit in byte, null se illimitato. */
    private function limiteMemoria(): ?int
    {
        if ($this->limiteMemoria !== null) {
            return $this->limiteMemoria;
        }

        $valore = trim((string) ini_get('memory_limit'));
        if ($valore === '' || $valore === '-1') {
            return null;
        }

        $numero = (int) $valore;

        return match (strtolower(substr($valore, -1))) {
            'g' => $numero * 1024 ** 3,
            'm' => $numero * 1024 ** 2,
            'k' => $numero * 1024,
            default => $numero,
        };
    }

    private function carica(string $percorso, int $tipo): GdImage
    {
        $immagine = match ($tipo) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($percorso),
            IMAGETYPE_PNG => @imagecreatefrompng($percorso),
            IMAGETYPE_WEBP => @imagecreatefromwebp($percorso),
            default => throw new FotoNonElaborabileException('Formato non supportato: usa JPG, PNG o WebP.'),
        };

        if (! $immagine instanceof GdImage) {
            throw new FotoNonElaborabileException('Il file non è un\'immagine leggibile.');
        }

        return $immagine;
    }

    /** Valore del tag EXIF Orientation (1 se assente o illeggibile). */
    private function orientamento(string $percorso): int
    {
        if (! function_exists('exif_read_data')) {
            return 1;
        }

        $exif = @exif_read_data($percorso);

        return is_array($exif) && isset($exif['Orientation']) ? (int) $exif['Orientation'] : 1;
    }

    /**
     * Applica rotazione/specchiatura del tag Orientation. imagerotate()
     * ruota in senso antiorario: -90 è un quarto di giro orario.
     */
    private function raddrizza(GdImage $immagine, int $orientamento): GdImage
    {
        switch ($orientamento) {
            case 2:
                imageflip($immagine, IMG_FLIP_HORIZONTAL);

                return $immagine;
            case 3:
                return $this->ruota($immagine, 180);
            case 4:
                imageflip($immagine, IMG_FLIP_VERTICAL);

                return $immagine;
            case 5: // trasposizione: orario + specchio orizzontale
                $ruotata = $this->ruota($immagine, -90);
                imageflip($ruotata, IMG_FLIP_HORIZONTAL);

                return $ruotata;
            case 6:
                return $this->ruota($immagine, -90);
            case 7: // trasversa: antiorario + specchio orizzontale
                $ruotata = $this->ruota($immagine, 90);
                imageflip($ruotata, IMG_FLIP_HORIZONTAL);

                return $ruotata;
            case 8:
                return $this->ruota($immagine, 90);
            default:
                return $immagine;
        }
    }

    private function ruota(GdImage $immagine, int $gradi): GdImage
    {
        $ruotata = imagerotate($immagine, $gradi, 0);
        if (! $ruotata instanceof GdImage) {
            throw new FotoNonElaborabileException('Impossibile raddrizzare la foto.');
        }
        imagedestroy($immagine);

        return $ruotata;
    }

    /** Ritaglio centrato 4:5 e ridimensionamento a 480 × 600 su fondo bianco. */
    private function ritagliaERidimensiona(GdImage $immagine): GdImage
    {
        $w = imagesx($immagine);
        $h = imagesy($immagine);
        $rapporto = self::LARGHEZZA / self::ALTEZZA;

        if ($w / $h > $rapporto) {
            $ritaglioH = $h;
            $ritaglioW = (int) round($h * $rapporto);
        } else {
            $ritaglioW = $w;
            $ritaglioH = (int) round($w / $rapporto);
        }
        $x = intdiv($w - $ritaglioW, 2);
        $y = intdiv($h - $ritaglioH, 2);

        $finale = imagecreatetruecolor(self::LARGHEZZA, self::ALTEZZA);
        // Fondo bianco per le PNG/WebP trasparenti (il JPEG non ha alfa)
        imagefill($finale, 0, 0, (int) imagecolorallocate($finale, 255, 255, 255));
        imagecopyresampled($finale, $immagine, 0, 0, $x, $y, self::LARGHEZZA, self::ALTEZZA, $ritaglioW, $ritaglioH);

        return $finale;
    }
}
