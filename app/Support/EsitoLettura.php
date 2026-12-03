<?php

namespace App\Support;

/**
 * Esito di una lettura di codice (check-in eventi con tessera o biglietto,
 * appello delle assemblee), issue #66.
 *
 * - esito: registrato, gia_registrato, non_trovato o non_valido (più
 *   "ripetuto", assegnato solo dall'importazione da file);
 * - messaggio: testo per l'operatore;
 * - corpo e stato: la risposta JSON dello scanner dal vivo, invariata
 *   rispetto ai controller precedenti.
 */
final class EsitoLettura
{
    public const REGISTRATO = 'registrato';

    public const GIA_REGISTRATO = 'gia_registrato';

    public const NON_TROVATO = 'non_trovato';

    public const NON_VALIDO = 'non_valido';

    /** Codice già letto più su nello stesso file: nessuna scrittura. */
    public const RIPETUTO = 'ripetuto';

    public const ESITI = [self::REGISTRATO, self::GIA_REGISTRATO, self::NON_TROVATO, self::NON_VALIDO, self::RIPETUTO];

    /**
     * @param  array<string, mixed>  $corpo
     */
    public function __construct(
        public readonly string $esito,
        public readonly string $messaggio,
        public readonly array $corpo = [],
        public readonly int $stato = 200,
    ) {}

    /**
     * @api usato dal riepilogo partials/riepilogo-letture-file
     */
    public static function etichetta(string $esito): string
    {
        return match ($esito) {
            self::REGISTRATO => 'Registrati',
            self::GIA_REGISTRATO => 'Già registrati',
            self::NON_TROVATO => 'Non trovati',
            self::NON_VALIDO => 'Non validi',
            self::RIPETUTO => 'Ripetuti nel file',
            default => $esito,
        };
    }
}
