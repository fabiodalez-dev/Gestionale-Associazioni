<?php

namespace App\Support\Media;

use Illuminate\Support\Facades\Storage;

/**
 * Un'immagine «di casa»: un file pubblico di questa installazione (disco
 * public o cartella assets). Un indirizzo di un altro sito farebbe sapere a
 * quel sito chi legge, e quando; uno interno qualsiasi farebbe aprire una
 * pagina del gestionale a chi guarda.
 */
final class ImmagineLocale
{
    public static function e(string $indirizzo): bool
    {
        // Le radici si cercano nell'indirizzo com'è scritto: in «http://sito%2Fstorage%2F@altro/»
        // la barra codificata non chiude il nome del sito, e il browser andrebbe su «altro»
        $percorso = (string) preg_replace('/[?#].*$/s', '', trim($indirizzo));
        $decodificato = rawurldecode($percorso);
        if (str_contains($decodificato, '..') || str_contains($decodificato, '\\') || preg_match('/[\x00-\x1F]/', $decodificato) === 1) {
            return false;
        }

        foreach (self::radici() as $radice) {
            if (strlen($percorso) > strlen($radice) && stripos($percorso, $radice) === 0) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> indirizzi completi e percorsi dalla radice del sito, con la barra finale */
    private static function radici(): array
    {
        $radici = [];
        foreach ([Storage::disk('public')->url(''), asset('storage'), asset('assets'), rtrim((string) config('app.url'), '/').'/storage', rtrim((string) config('app.url'), '/').'/assets'] as $url) {
            $url = rtrim($url, '/').'/';
            $radici[] = $url;
            $percorso = (string) parse_url($url, PHP_URL_PATH);
            if (strlen($percorso) > 1) {
                $radici[] = $percorso;
            }
        }

        return array_values(array_unique($radici));
    }
}
