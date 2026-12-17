<?php

namespace App\Settings;

/**
 * Certificati medici dei soci (issue #83, ASD e SSD): promemoria a più
 * scadenze e controllo facoltativo al check-in.
 */
class CertificatiMediciSettings extends ImpostazioniAssociazione
{
    /** Step predefiniti: un mese prima, una settimana prima, il giorno della scadenza. */
    public const PROMEMORIA_DEFAULT = [30, 7, 0];

    /** @var list<int> Giorni prima della scadenza per i promemoria, decrescenti. */
    public array $promemoria;

    /** Se vero il check-in rifiuta i soci senza un certificato medico valido. */
    public bool $obbligatorio_checkin;

    public static function group(): string
    {
        return 'certificati_medici';
    }

    /** Nessuna colonna corrispondente su `associazioni`. */
    public static function colonne(): array
    {
        return [];
    }

    protected static function normalizza(array $valori): array
    {
        $promemoria = $valori['promemoria'] ?? null;
        $promemoria = is_array($promemoria)
            ? array_values(array_unique(array_filter(array_map('intval', $promemoria), fn (int $g) => $g >= 0 && $g <= 365)))
            : [];
        rsort($promemoria);

        return [
            'promemoria' => $promemoria !== [] ? $promemoria : self::PROMEMORIA_DEFAULT,
            'obbligatorio_checkin' => filter_var($valori['obbligatorio_checkin'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
    }
}
