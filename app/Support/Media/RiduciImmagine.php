<?php

namespace App\Support\Media;

use Illuminate\Http\UploadedFile;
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
 * metadati EXIF. Una foto piccola CON EXIF viene comunque ricodificata:
 * il GPS non deve restare nel file salvato.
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
     * @return bool true se il file è stato riscritto
     */
    public static function applica(UploadedFile|string $file): bool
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

        $grande = max($info[0], $info[1]) > self::LATO_MASSIMO;
        if (! $grande && ! self::haExif($percorso)) {
            return false;
        }

        try {
            // loadFile applica l'orientamento EXIF (autoRotate)
            $immagine = Image::useImageDriver(ImageDriver::Gd)->loadFile($percorso);

            if (max($immagine->getWidth(), $immagine->getHeight()) > self::LATO_MASSIMO) {
                $immagine->getWidth() >= $immagine->getHeight()
                    ? $immagine->width(self::LATO_MASSIMO)
                    : $immagine->height(self::LATO_MASSIMO);
            }

            $immagine->format($formato);
            if ($formato !== 'png') {
                $immagine->quality(self::QUALITA);
            }
            $immagine->save($percorso);
        } catch (Throwable $e) {
            report($e);

            return false;
        } finally {
            clearstatcache(true, $percorso);
        }

        return true;
    }

    /**
     * Blocco EXIF nel file: APP1 "Exif\0\0" del JPEG, chunk "EXIF" del WebP,
     * chunk "eXIf" del PNG. Basta l'inizio del file, dove stanno i metadati.
     */
    private static function haExif(string $percorso): bool
    {
        $testa = (string) @file_get_contents($percorso, false, null, 0, 256 * 1024);

        return str_contains($testa, "Exif\0\0")
            || str_contains($testa, 'EXIF')
            || str_contains($testa, 'eXIf');
    }
}
