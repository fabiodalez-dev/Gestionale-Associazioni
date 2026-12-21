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
 * Dopo la decodifica la riduce subito, così rotazione e ritaglio non ne
 * fanno una seconda copia a piena risoluzione: una foto da 12 MP sta in un
 * memory_limit da 128M.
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
        // Subito giù di scala: la rotazione lavora sulla copia piccola, così
        // in memoria resta una sola immagine a piena risoluzione.
        $immagine = $this->riduci($immagine);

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

        // Solo l'originale decodificato: rotazione e ritaglio lavorano sulla
        // copia ridotta (riduci), che pesa pochi MB
        $necessaria = $pixel * self::BYTE_PER_PIXEL;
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

    /**
     * Riduce l'immagine finché il lato corto è ALTEZZA px (mai ingrandisce):
     * comunque venga ruotata, il ritaglio 4:5 resta almeno 480 × 600.
     * Libera l'originale.
     */
    private function riduci(GdImage $immagine): GdImage
    {
        $w = imagesx($immagine);
        $h = imagesy($immagine);
        $scala = self::ALTEZZA / min($w, $h);
        if ($scala >= 1) {
            return $immagine;
        }

        $nuovaW = max(1, (int) round($w * $scala));
        $nuovaH = max(1, (int) round($h * $scala));
        $ridotta = imagecreatetruecolor($nuovaW, $nuovaH);
        // Fondo bianco per le PNG/WebP trasparenti (il JPEG non ha alfa)
        imagefill($ridotta, 0, 0, (int) imagecolorallocate($ridotta, 255, 255, 255));
        imagecopyresampled($ridotta, $immagine, 0, 0, 0, 0, $nuovaW, $nuovaH, $w, $h);
        imagedestroy($immagine);

        return $ridotta;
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
        // Fondo bianco per le PNG/WebP trasparenti piccole, non passate da riduci
        imagefill($finale, 0, 0, (int) imagecolorallocate($finale, 255, 255, 255));
        imagecopyresampled($finale, $immagine, 0, 0, $x, $y, self::LARGHEZZA, self::ALTEZZA, $ritaglioW, $ritaglioH);

        return $finale;
    }
}
