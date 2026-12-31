<?php

namespace App\Support\Media;

use GdImage;
use Illuminate\Http\UploadedFile;
use RuntimeException;
use Spatie\Image\Enums\ImageDriver;
use Spatie\Image\Image;
use Throwable;

/**
 * Riduce sul posto le foto caricate, prima di addMedia: una foto del
 * telefono (4000x3000, diversi MB, coordinate GPS nell'EXIF) diventa
 * un'immagine con il lato lungo di LATO_MASSIMO px, raddrizzata secondo
 * l'orientamento EXIF e senza metadati.
 *
 * Solo JPEG, PNG e WebP, riconosciuti dal contenuto. Restano intatti, byte
 * per byte, i PDF e gli altri file, e le immagini già piccole senza
 * metadati. Una foto piccola CON metadati (EXIF, XMP, IPTC, testo nei PNG)
 * viene comunque ricodificata: il GPS non deve restare nel file salvato.
 *
 * Usa sempre il driver GD: a differenza di Imagick, la ricodifica GD non
 * copia mai i metadati. Senza GD, o se la ricodifica fallisce, il file
 * resta com'era (l'upload non si blocca). Lo stesso senza exif o fileinfo:
 * spatie ne ha bisogno per leggere l'orientamento, e una ricodifica che
 * toglie il tag Orientation senza ruotare i pixel salverebbe di lato le
 * foto verticali del telefono (il viewer non potrebbe più raddrizzarle).
 *
 * Oltre PIXEL_MASSIMI il file resta com'era senza essere decodificato: GD
 * alloca 4 byte per pixel fuori dal memory_limit di PHP, e un PNG
 * palettizzato di pochi KB può dichiarare 20000x20000 pixel (1,6 GB).
 */
final class RiduciImmagine
{
    public const LATO_MASSIMO = 2000;

    /**
     * Pixel oltre i quali l'immagine non viene decodificata: 50 MP (circa
     * 200 MB in GD) comprendono le foto dei telefoni da 50 MP (8160x6120).
     */
    public const PIXEL_MASSIMI = 50_000_000;

    private const QUALITA = 85;

    /** Un file già archiviato si ricodifica una volta in più: si perde il meno possibile. */
    private const QUALITA_ARCHIVIO = 95;

    /**
     * Estensioni senza le quali il file resta com'era: GD per ricodificare,
     * exif e fileinfo per l'orientamento (GdDriver::setExif). Pubblica solo
     * perché i test possano simularne la mancanza.
     *
     * @var list<string>
     */
    public static array $estensioni = ['gd', 'exif', 'fileinfo'];

    /** @var array<string, string> mime => formato di salvataggio */
    private const FORMATI = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    /**
     * True se il file è un'immagine che dichiara più di PIXEL_MASSIMI pixel:
     * applica() la lascerebbe com'è, metadati compresi. Legge solo
     * l'intestazione, senza decodificare.
     */
    public static function oltreIlLimite(UploadedFile|string $file): bool
    {
        $percorso = $file instanceof UploadedFile ? $file->getRealPath() : $file;
        if (! is_string($percorso) || ! is_file($percorso)) {
            return false;
        }
        $info = @getimagesize($percorso);

        return $info !== false && $info[0] * $info[1] > self::PIXEL_MASSIMI;
    }

    /**
     * True se è un'immagine che ha ancora metadati. Un file di altro tipo non ne ha di questi.
     *
     * @phpstan-impure dopo applica() la risposta può cambiare
     */
    public static function conMetadati(UploadedFile|string $file): bool
    {
        $percorso = $file instanceof UploadedFile ? $file->getRealPath() : $file;
        $info = is_string($percorso) && is_file($percorso) ? @getimagesize($percorso) : false;
        $formato = $info !== false ? (self::FORMATI[$info['mime']] ?? null) : null;

        return $formato !== null && self::haMetadati((string) $percorso, $formato);
    }

    /**
     * Per le immagini che vede chiunque: applica() e poi controlla che i
     * metadati non ci siano più.
     */
    public static function ripulisci(UploadedFile $file): bool
    {
        self::applica($file);
        $percorso = $file->getRealPath();
        $info = is_string($percorso) ? @getimagesize($percorso) : false;
        $formato = $info !== false ? (self::FORMATI[$info['mime']] ?? null) : null;

        return $formato !== null && ! self::oltreIlLimite($file) && ! self::haMetadati((string) $percorso, $formato);
    }

    /**
     * Si lavora su una copia nella stessa cartella, che prende il posto
     * dell'originale solo se è intera e pulita: con il disco pieno o un
     * processo interrotto resta il file di prima.
     *
     * @param  bool  $riduci  false per un file già archiviato: si tolgono i metadati e resta grande com'è
     * @return bool true se il file è stato riscritto
     */
    public static function applica(UploadedFile|string $file, bool $riduci = true): bool
    {
        $percorso = $file instanceof UploadedFile ? $file->getRealPath() : $file;
        if (! is_string($percorso) || ! is_file($percorso)) {
            return false;
        }
        foreach (self::$estensioni as $estensione) {
            if (! extension_loaded($estensione)) {
                return false;
            }
        }

        $info = @getimagesize($percorso);
        $formato = $info !== false ? (self::FORMATI[$info['mime']] ?? null) : null;
        if ($formato === null) {
            return false;
        }

        if ($info[0] * $info[1] > self::PIXEL_MASSIMI) {
            return false;
        }

        $grande = $riduci && max($info[0], $info[1]) > self::LATO_MASSIMO;
        if (! $grande && ! self::haMetadati($percorso, $formato)) {
            return false;
        }

        $copia = null;
        try {
            // loadFile applica l'orientamento EXIF (autoRotate)
            $immagine = Image::useImageDriver(ImageDriver::Gd)->loadFile($percorso);

            if ($grande) {
                self::senzaTavolozza($immagine->image());
                $immagine->getWidth() >= $immagine->getHeight()
                    ? $immagine->width(self::LATO_MASSIMO)
                    : $immagine->height(self::LATO_MASSIMO);
            }

            $immagine->format($formato);
            if ($formato !== 'png') {
                $immagine->quality($riduci ? self::QUALITA : self::QUALITA_ARCHIVIO);
            }

            $copia = (string) tempnam(dirname($percorso), 'foto');
            $immagine->save($copia);
            if (! self::intera($copia, $formato) || self::haMetadati($copia, $formato)) {
                throw new RuntimeException('Copia senza metadati non riuscita: resta il file di prima');
            }
            // tempnam crea file leggibili solo da chi li crea
            chmod($copia, (int) fileperms($percorso) & 0777);
            // Da terminale, magari come root: il file deve restare di chi serve le pagine
            if (fileowner($copia) !== fileowner($percorso) && ! @chown($copia, (int) fileowner($percorso))) {
                throw new RuntimeException('Il file è di un altro utente: va ripulito da quello che serve il sito');
            }
            if (filegroup($copia) !== filegroup($percorso)) {
                @chgrp($copia, (int) filegroup($percorso));
            }
            if (! rename($copia, $percorso)) {
                throw new RuntimeException('Copia senza metadati non salvata: resta il file di prima');
            }
        } catch (Throwable $e) {
            report($e);

            return false;
        } finally {
            if ($copia !== null && is_file($copia)) {
                @unlink($copia);
            }
            clearstatcache(true, $percorso);
        }

        return true;
    }

    /**
     * Un PNG a tavolozza con il fondo trasparente, ridotto così com'è,
     * diventa nero: i colori passano prima a 32 bit, con la loro trasparenza.
     */
    private static function senzaTavolozza(mixed $gd): void
    {
        if ($gd instanceof GdImage && ! imageistruecolor($gd)) {
            imagepalettetotruecolor($gd);
            imagecolortransparent($gd, -1);
            imagealphablending($gd, false);
            imagesavealpha($gd, true);
        }
    }

    /** Il file finisce come deve: con il disco pieno resterebbe a metà. */
    private static function intera(string $percorso, string $formato): bool
    {
        clearstatcache(true, $percorso);
        $byte = (int) @filesize($percorso);
        if ($byte < 12) {
            return false;
        }

        return match ($formato) {
            'jpg' => file_get_contents($percorso, offset: $byte - 2) === "\xFF\xD9",
            'png' => file_get_contents($percorso, offset: $byte - 8, length: 4) === 'IEND',
            default => unpack('V', (string) file_get_contents($percorso, offset: 4, length: 4))[1] + 8 === $byte,
        };
    }

    /**
     * Blocchi di metadati nell'intestazione del file, letti segmento per
     * segmento (non una ricerca di stringhe nei dati compressi, che dà falsi
     * positivi): APP1 (EXIF, XMP) e APP13 (IPTC) del JPEG; eXIf, iTXt, tEXt
     * e zTXt del PNG (l'XMP sta in iTXt); EXIF e "XMP " del WebP. Se la
     * struttura non si riesce a leggere, nel dubbio risponde true.
     */
    private static function haMetadati(string $percorso, string $formato): bool
    {
        $handle = @fopen($percorso, 'rb');
        if ($handle === false) {
            return true;
        }

        try {
            return match ($formato) {
                'jpg' => self::jpegHaMetadati($handle),
                'png' => self::pngHaMetadati($handle),
                default => self::webpHaMetadati($handle),
            };
        } finally {
            fclose($handle);
        }
    }

    /** @param resource $handle */
    private static function jpegHaMetadati($handle): bool
    {
        if (fread($handle, 2) !== "\xFF\xD8") {
            return true;
        }

        for ($segmenti = 0; $segmenti < 256; $segmenti++) {
            $marker = self::leggi($handle, 2);
            if ($marker === null || $marker[0] !== "\xFF") {
                return true;
            }
            $tipo = ord($marker[1]);
            while ($tipo === 0xFF) {
                // byte di riempimento prima del marker
                $byte = self::leggi($handle, 1);
                if ($byte === null) {
                    return true;
                }
                $tipo = ord($byte);
            }

            // SOS / EOI: dopo cominciano i dati dell'immagine
            if ($tipo === 0xDA || $tipo === 0xD9) {
                return false;
            }
            // Marker senza lunghezza (RSTn, TEM)
            if (($tipo >= 0xD0 && $tipo <= 0xD7) || $tipo === 0x01) {
                continue;
            }

            $lunghezza = self::leggi($handle, 2);
            if ($lunghezza === null) {
                return true;
            }
            $byte = unpack('n', $lunghezza)[1] - 2;
            if ($byte < 0) {
                return true;
            }
            // APP1 (EXIF, XMP) e APP13 (IPTC/Photoshop)
            if ($tipo === 0xE1 || $tipo === 0xED) {
                return true;
            }
            if (fseek($handle, $byte, SEEK_CUR) !== 0) {
                return true;
            }
        }

        return true;
    }

    /** @param resource $handle */
    private static function pngHaMetadati($handle): bool
    {
        if (fread($handle, 8) !== "\x89PNG\r\n\x1A\n") {
            return true;
        }

        // GD scrive IDAT da 8 KB: un PNG di 2000x2000 ne ha qualche migliaio
        for ($chunk = 0; $chunk < 65536; $chunk++) {
            $testa = self::leggi($handle, 8);
            if ($testa === null) {
                return true;
            }
            $lunghezza = unpack('N', substr($testa, 0, 4))[1];
            $tipo = substr($testa, 4, 4);

            if (in_array($tipo, ['eXIf', 'iTXt', 'tEXt', 'zTXt'], true)) {
                return true;
            }
            // I chunk di testo possono stare anche dopo IDAT: si scorrono
            // tutti fino a IEND, saltando i dati
            if ($tipo === 'IEND') {
                return false;
            }
            // dati + CRC
            if (fseek($handle, $lunghezza + 4, SEEK_CUR) !== 0) {
                return true;
            }
        }

        return true;
    }

    /** @param resource $handle */
    private static function webpHaMetadati($handle): bool
    {
        $testa = self::leggi($handle, 12);
        if ($testa === null || ! str_starts_with($testa, 'RIFF') || substr($testa, 8, 4) !== 'WEBP') {
            return true;
        }

        for ($chunk = 0; $chunk < 1024; $chunk++) {
            $intestazione = fread($handle, 8);
            if ($intestazione === '' || $intestazione === false) {
                return false;
            }
            if (strlen($intestazione) < 8) {
                return true;
            }
            $tipo = substr($intestazione, 0, 4);
            if ($tipo === 'EXIF' || $tipo === 'XMP ') {
                return true;
            }
            $lunghezza = unpack('V', substr($intestazione, 4, 4))[1];
            // i chunk RIFF sono allineati a 2 byte
            if (fseek($handle, $lunghezza + ($lunghezza % 2), SEEK_CUR) !== 0) {
                return true;
            }
        }

        return true;
    }

    /**
     * Esattamente $byte byte, o null se il file finisce prima.
     *
     * @param  resource  $handle
     * @param  int<1, max>  $byte
     */
    private static function leggi($handle, int $byte): ?string
    {
        $dati = fread($handle, $byte);

        return is_string($dati) && strlen($dati) === $byte ? $dati : null;
    }
}
