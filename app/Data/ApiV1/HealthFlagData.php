<?php

namespace App\Data\ApiV1;

use App\Models\Associazione;
use App\Settings\AsdSettings;
use App\Settings\GoogleCalendarSettings;
use App\Settings\IscrizioniSettings;
use App\Settings\PartecipazioneSettings;
use Spatie\LaravelData\Data;

/**
 * Interruttori dell'associazione esposti da GET /api/v1/health: solo
 * impostazioni già esistenti, nessun nuovo concetto di "modulo attivo".
 */
class HealthFlagData extends Data
{
    public function __construct(
        /** Sito pubblico dell'associazione attivo. */
        public bool $frontend_pubblico,
        /** Iscrizioni dei soci aperte. */
        public bool $iscrizioni_aperte,
        /** Rubrica interna dei soci attiva. */
        public bool $rubrica,
        /** Sincronizzazione con Google Calendar attiva e configurata. */
        public bool $google_calendar,
        /** Modalità ASD/SSD attiva (issue #83). */
        public bool $asd,
    ) {}

    public static function fromAssociazione(Associazione $associazione): self
    {
        return new self(
            frontend_pubblico: (bool) $associazione->frontend_pubblico_attivo,
            iscrizioni_aperte: IscrizioniSettings::per($associazione)->iscrizioni_socio_aperte,
            rubrica: PartecipazioneSettings::per($associazione)->rubrica_attiva,
            google_calendar: GoogleCalendarSettings::per($associazione)->attivaEConfigurata(),
            asd: AsdSettings::per($associazione)->attiva,
        );
    }
}
