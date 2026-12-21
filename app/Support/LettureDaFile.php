<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;

/**
 * Codici letti da un file esportato da un lettore di codici (issue #66),
 * usato dalla revisione inventariale (#64), dal check-in eventi e
 * dall'appello delle assemblee.
 *
 * - toglie il BOM UTF-8 iniziale;
 * - divide le righe su \r\n, \r e \n;
 * - nei .csv prende la prima colonna, con separatore ; o , riconosciuto
 *   dalla prima riga non vuota (le virgolette vengono rimosse da str_getcsv);
 * - fa trim e salta le righe vuote.
 *
 * Restituisce le righe con il loro numero (1-based nel file), così il
 * riepilogo può indicare la riga di un codice non riuscito.
 */
final class LettureDaFile
{
    /** Righe massime accettate in un file. */
    public const MAX_RIGHE = 2000;

    /** Dimensione massima del file, in kilobyte (regola "max" di Laravel). */
    public const MAX_KB = 512;

    /**
     * @return array<int, string> numero di riga => codice
     */
    public static function codici(UploadedFile $file): array
    {
        $estensione = strtolower($file->getClientOriginalExtension());

        return self::daTesto((string) file_get_contents($file->getRealPath()), $estensione === 'csv');
    }

    /**
     * @return array<int, string> numero di riga => codice
     */
    public static function daTesto(string $contenuto, bool $csv = false): array
    {
        if (str_starts_with($contenuto, "\xEF\xBB\xBF")) {
            $contenuto = substr($contenuto, 3);
        }

        $righe = preg_split('/\r\n|\r|\n/', $contenuto) ?: [];
        $separatore = $csv ? self::separatore($righe) : null;

        $codici = [];
        foreach ($righe as $indice => $riga) {
            if ($separatore !== null && trim($riga) !== '') {
                $riga = (string) (str_getcsv($riga, $separatore, '"', '')[0] ?? '');
            }

            $codice = trim($riga);
            if ($codice === '') {
                continue;
            }

            $codici[$indice + 1] = $codice;
        }

        return $codici;
    }

    /**
     * @param  list<string>  $righe
     */
    private static function separatore(array $righe): string
    {
        foreach ($righe as $riga) {
            if (trim($riga) === '') {
                continue;
            }

            return substr_count($riga, ';') >= substr_count($riga, ',') && str_contains($riga, ';') ? ';' : ',';
        }

        return ',';
    }
}
