<?php

namespace App\Settings;

use App\Models\Socio;
use DateTimeInterface;
use Illuminate\Support\Carbon;

/**
 * Certificati medici dei soci (issue #83, ASD e SSD): promemoria a più
 * scadenze, controllo facoltativo al check-in, esenzione dei bambini sotto
 * i 6 anni (#101).
 */
class CertificatiMediciSettings extends ImpostazioniAssociazione
{
    /** Step predefiniti: un mese prima, una settimana prima, il giorno della scadenza. */
    public const PROMEMORIA_DEFAULT = [30, 7, 0];

    /** @var list<int> Giorni prima della scadenza per i promemoria, decrescenti. */
    public array $promemoria;

    /** Età sotto la quale l'attività non agonistica non richiede il certificato. */
    public const ETA_ESENZIONE = 6;

    /** Se vero il check-in rifiuta i soci senza un certificato medico valido. */
    public bool $obbligatorio_checkin;

    /** Se vero i soci che non hanno ancora compiuto 6 anni sono in regola senza certificato (#101). */
    public bool $esenzione_sotto_6_anni;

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
            // Attiva di default, anche per le associazioni che hanno già salvato le impostazioni
            'esenzione_sotto_6_anni' => filter_var($valori['esenzione_sotto_6_anni'] ?? true, FILTER_VALIDATE_BOOLEAN),
        ];
    }

    /**
     * Il socio è esente dal certificato alla data indicata (default: oggi):
     * esenzione attiva e 6 anni non ancora compiuti. Senza data di nascita
     * il socio non è esente.
     */
    public function esente(Socio $socio, DateTimeInterface|string|null $allaData = null): bool
    {
        if (! $this->esenzione_sotto_6_anni || $socio->data_nascita === null) {
            return false;
        }

        $riferimento = Carbon::parse($allaData ?? now())->startOfDay();

        return $socio->data_nascita->copy()->startOfDay()->addYears(self::ETA_ESENZIONE)->gt($riferimento);
    }
}
