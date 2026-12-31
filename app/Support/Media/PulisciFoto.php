<?php

namespace App\Support\Media;

use App\Models\Documento;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Le foto già salvate, prima di mostrarle ad altri: senza luogo dello scatto,
 * telefono o autore, e grandi come prima. Rispondono true se di dati nascosti
 * non ce ne sono (più), false se la foto è rimasta com'era.
 */
final class PulisciFoto
{
    public static function percorso(?string $percorso): bool
    {
        // Se il file non c'è più, non c'è niente da togliere
        if ($percorso === null || ! RiduciImmagine::conMetadati($percorso)) {
            return true;
        }

        return RiduciImmagine::applica($percorso, riduci: false) && ! RiduciImmagine::conMetadati($percorso);
    }

    public static function media(Media $media): bool
    {
        if (! self::percorso($media->getPath())) {
            return false;
        }
        if (is_file($media->getPath()) && ($byte = (int) filesize($media->getPath())) !== (int) $media->size) {
            $media->update(['size' => $byte]);
        }

        return true;
    }

    /** Anche i documenti del vecchio programma, che hanno solo il percorso. */
    public static function documento(Documento $documento): bool
    {
        $percorso = $documento->percorsoAssoluto();
        if ($percorso === null || ! RiduciImmagine::conMetadati($percorso)) {
            return true;
        }
        $media = $documento->getFirstMedia(Documento::COLLEZIONE_FILE);
        if (! ($media === null ? self::percorso($percorso) : self::media($media))) {
            return false;
        }

        return $documento->update(['dimensione_kb' => (int) ceil((int) filesize($percorso) / 1024)]);
    }
}
