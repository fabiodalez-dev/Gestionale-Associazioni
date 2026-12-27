<?php

namespace App\Settings;

use App\Models\Associazione;

/**
 * Iscrizione dei soci: apertura, modalità (preiscrizione o diretta), schema
 * del modulo pubblico e campi obbligatori di scheda socio e preiscrizione.
 */
class IscrizioniSettings extends ImpostazioniAssociazione
{
    public bool $iscrizioni_socio_aperte;

    /** Associazione::MODALITA_PREISCRIZIONE o MODALITA_DIRETTA. */
    public string $modalita_iscrizione;

    /** Schema del modulo pubblico (FormIscrizioneService), null = default. */
    public ?array $iscrizione_form_config;

    /** Campi obbligatori per contesto (RequiredFieldsConfig), null = nessuno. */
    public ?array $campi_obbligatori_config;

    /** Giorni per decidere su una domanda, 0 = nessun termine. */
    public int $giorni_decisione;

    /** Giorni per il ricorso contro un rifiuto, 0 = non previsto dallo statuto. */
    public int $ricorso_giorni;

    /** Data di nascita dei candidati nell'allegato al verbale con le ammissioni. */
    public bool $seduta_data_nascita;

    /** Motivo del rigetto nello stesso allegato, sotto la tabella. */
    public bool $seduta_motivo_rifiuto;

    public static function group(): string
    {
        return 'iscrizioni';
    }

    /** Queste non hanno mai avuto una colonna su `associazioni`. */
    public static function colonne(): array
    {
        return array_values(array_diff(static::proprieta(), ['giorni_decisione', 'ricorso_giorni', 'seduta_data_nascita', 'seduta_motivo_rifiuto']));
    }

    public function diretta(): bool
    {
        return $this->modalita_iscrizione === Associazione::MODALITA_DIRETTA;
    }

    protected static function normalizza(array $valori): array
    {
        $modalita = $valori['modalita_iscrizione'] ?? null;

        return [
            'iscrizioni_socio_aperte' => filter_var($valori['iscrizioni_socio_aperte'] ?? true, FILTER_VALIDATE_BOOLEAN),
            'modalita_iscrizione' => in_array($modalita, Associazione::MODALITA_ISCRIZIONE, true)
                ? $modalita
                : Associazione::MODALITA_PREISCRIZIONE,
            'giorni_decisione' => max(0, min(365, (int) ($valori['giorni_decisione'] ?? 60))),
            'ricorso_giorni' => max(0, min(365, (int) ($valori['ricorso_giorni'] ?? 0))),
            'seduta_data_nascita' => filter_var($valori['seduta_data_nascita'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'seduta_motivo_rifiuto' => filter_var($valori['seduta_motivo_rifiuto'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'iscrizione_form_config' => is_array($valori['iscrizione_form_config'] ?? null) && $valori['iscrizione_form_config'] !== []
                ? $valori['iscrizione_form_config']
                : null,
            'campi_obbligatori_config' => is_array($valori['campi_obbligatori_config'] ?? null) && $valori['campi_obbligatori_config'] !== []
                ? $valori['campi_obbligatori_config']
                : null,
        ];
    }
}
