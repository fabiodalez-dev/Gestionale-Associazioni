<?php

namespace App\Http\Requests\Struttura;

use App\Settings\AsdSettings;
use Illuminate\Validation\Rule;

/**
 * Modalità ASD/SSD della pagina configurazioni (issue #83). I giorni dei
 * promemoria arrivano come testo ("30, 7"): AsdSettings li riduce a un
 * elenco di interi senza duplicati.
 */
class AsdRequest extends ConfigurazioniRequest
{
    private const REGEX_GIORNI = '/^\s*(\d{1,3}\s*([,;\s]\s*\d{1,3}\s*)*)?$/';

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'attiva' => ['nullable', 'boolean'],
            'tipo_ente' => ['required', Rule::in(array_keys(AsdSettings::TIPI_ENTE))],
            'certificati_promemoria_prima' => ['nullable', 'string', 'max:60', 'regex:'.self::REGEX_GIORNI],
            'certificati_promemoria_dopo' => ['nullable', 'string', 'max:60', 'regex:'.self::REGEX_GIORNI],
            'certificato_blocco_checkin' => ['required', Rule::in(array_keys(AsdSettings::MODALITA_CHECKIN))],
            'certificato_eta_esenzione' => ['required', 'integer', 'min:0', 'max:18'],
            'mese_inizio_stagione' => ['nullable', 'integer', 'min:1', 'max:12'],
            'certificato_blocco_ambito' => ['nullable', Rule::in(array_keys(AsdSettings::AMBITI_CERTIFICATO))],
            'carnet_senza_ingressi' => ['nullable', Rule::in(array_keys(AsdSettings::MODALITA_CARNET))],
            'carnet_scala_al_kiosk' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'tipo_ente' => 'tipo di ente',
            'certificati_promemoria_prima' => 'promemoria prima della scadenza',
            'certificati_promemoria_dopo' => 'promemoria dopo la scadenza',
            'certificato_blocco_checkin' => 'controllo al check-in',
            'certificato_eta_esenzione' => 'età di esenzione',
            'mese_inizio_stagione' => 'mese di inizio della stagione',
            'certificato_blocco_ambito' => 'ambito del controllo',
            'carnet_senza_ingressi' => 'lezione senza ingressi',
            'carnet_scala_al_kiosk' => 'scalo al kiosk delle presenze',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'certificati_promemoria_prima.regex' => 'Scrivi i giorni come numeri separati da virgole (es. 30, 7).',
            'certificati_promemoria_dopo.regex' => 'Scrivi i giorni come numeri separati da virgole (es. 1, 15).',
        ];
    }
}
