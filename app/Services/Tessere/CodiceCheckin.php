<?php

namespace App\Services\Tessere;

/**
 * Riconoscimento del codice letto al check-in di un evento (issue #66):
 * la stessa classificazione che lo scanner fa in JavaScript
 * (resources/views/tessere/checkin.blade.php), portata in PHP per i codici
 * importati da file.
 *
 * - URL con /verifica-biglietto/{64 hex} → biglietto (qr_token);
 * - URL di verifica tessera (?t= o /verifica-tessera/{uuid}) → tessera_id;
 * - 64 caratteri esadecimali → biglietto (qr_token);
 * - PRN-… → biglietto (codice);
 * - UUID → tessera_id;
 * - altro testo → numero tessera, poi numero socio.
 *
 * Con gli stessi limiti di lunghezza delle richieste dello scanner
 * (CheckinBigliettoRequest, CheckinTesseraRequest): un codice più lungo
 * non è riconosciuto.
 */
final class CodiceCheckin
{
    public const BIGLIETTO = 'biglietto';

    public const TESSERA = 'tessera';

    /** Come codice max:20 di CheckinBigliettoRequest. */
    public const MAX_CODICE_BIGLIETTO = 20;

    /** Come numero_tessera e numero_socio max:50 di CheckinTesseraRequest. */
    public const MAX_NUMERO = 50;

    private const UUID = '[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}';

    /**
     * @return array{tipo: string, dati: array<string, string>}|null null se è un URL non riconosciuto o un codice troppo lungo
     */
    public static function classifica(string $letto): ?array
    {
        $testo = trim($letto);
        if ($testo === '') {
            return null;
        }

        if (preg_match('#^https?://#i', $testo) === 1) {
            $percorso = (string) parse_url($testo, PHP_URL_PATH);

            if (preg_match('#verifica-biglietto/([a-f0-9]{64})#i', $percorso, $m) === 1) {
                return self::biglietto(['qr_token' => strtolower($m[1])]);
            }

            parse_str((string) parse_url($testo, PHP_URL_QUERY), $query);
            $uuid = is_string($query['t'] ?? null) ? $query['t'] : '';
            if ($uuid === '' && preg_match('#verifica-tessera/('.self::UUID.')#i', $percorso, $m) === 1) {
                $uuid = $m[1];
            }

            if ($uuid === '') {
                return null;
            }

            $testo = $uuid;
        }

        if (preg_match('/^[a-f0-9]{64}$/i', $testo) === 1) {
            return self::biglietto(['qr_token' => strtolower($testo)]);
        }

        if (preg_match('/^PRN-/i', $testo) === 1) {
            return mb_strlen($testo) > self::MAX_CODICE_BIGLIETTO
                ? null
                : self::biglietto(['codice' => strtoupper($testo)]);
        }

        if (preg_match('/^'.self::UUID.'$/i', $testo) === 1) {
            return ['tipo' => self::TESSERA, 'dati' => ['tessera_id' => strtolower($testo)]];
        }

        if (mb_strlen($testo) > self::MAX_NUMERO) {
            return null;
        }

        return ['tipo' => self::TESSERA, 'dati' => ['numero_tessera' => $testo, 'numero_socio' => $testo]];
    }

    /**
     * Chiave per riconoscere lo stesso codice ripetuto in un file: i codici
     * PRN- valgono in maiuscolo, i token e gli UUID in minuscolo.
     */
    public static function chiave(string $letto): string
    {
        $classificato = self::classifica($letto);
        if ($classificato === null) {
            return trim($letto);
        }

        return $classificato['tipo'].':'.implode('|', $classificato['dati']);
    }

    /**
     * @param  array<string, string>  $dati
     * @return array{tipo: string, dati: array<string, string>}
     */
    private static function biglietto(array $dati): array
    {
        return ['tipo' => self::BIGLIETTO, 'dati' => $dati];
    }
}
