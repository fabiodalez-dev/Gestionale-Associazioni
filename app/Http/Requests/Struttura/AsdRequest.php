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
            'certificati_promemoria_prima' => ['nullable', 'string', 'max:60', 'regex:'.self::REGEX_GIORNI, $this->giorniNellIntervallo(AsdSettings::GIORNI_MINIMI_PRIMA)],
            'certificati_promemoria_dopo' => ['nullable', 'string', 'max:60', 'regex:'.self::REGEX_GIORNI, $this->giorniNellIntervallo(AsdSettings::GIORNI_MINIMI_DOPO)],
            'certificato_blocco_checkin' => ['required', Rule::in(array_keys(AsdSettings::MODALITA_CHECKIN))],
            'certificato_eta_esenzione' => ['required', 'integer', 'min:0', 'max:'.AsdSettings::ETA_ESENZIONE_MASSIMA],
            'mese_inizio_stagione' => ['nullable', 'integer', 'min:1', 'max:12'],
            'certificato_blocco_ambito' => ['nullable', Rule::in(array_keys(AsdSettings::AMBITI_CERTIFICATO))],
            'carnet_senza_ingressi' => ['nullable', Rule::in(array_keys(AsdSettings::MODALITA_CARNET))],
            'carnet_scala_al_kiosk' => ['nullable', 'boolean'],
            'carnet_soglia_avviso' => ['nullable', 'integer', 'min:0', 'max:100'],
            'carnet_giorni_scadenza' => ['nullable', 'integer', 'min:0', 'max:'.AsdSettings::CARNET_GIORNI_SCADENZA_MASSIMI],
            // Soglie dei compensi degli istruttori (fase 4): righe vuote scartate
            'compensi_soglie' => ['nullable', 'array', 'max:'.AsdSettings::MASSIMO_SOGLIE_COMPENSI],
            'compensi_soglie.*.etichetta' => ['nullable', 'string', 'max:80', 'required_with:compensi_soglie.*.importo'],
            'compensi_soglie.*.importo' => ['nullable', 'numeric', 'min:0.01', 'max:99999999', 'required_with:compensi_soglie.*.etichetta'],
            'compensi_percentuale_avviso' => ['nullable', 'integer', 'min:1', 'max:100'],
            // Firma e certificato nei moduli pubblici (fase 5)
            'firma_modulo' => ['nullable', Rule::in(array_keys(AsdSettings::MODALITA_MODULO))],
            'certificato_modulo' => ['nullable', Rule::in(array_keys(AsdSettings::MODALITA_MODULO))],
            'familiari_modulo' => ['nullable', 'integer', 'min:0', 'max:'.AsdSettings::FAMILIARI_MASSIMI],
            'cf_tutore_modulo' => ['nullable', Rule::in(array_keys(AsdSettings::MODALITA_MODULO))],
        ];
    }

    /**
     * Ogni giorno da $minimo (0 = il giorno della scadenza, solo prima) a
     * 365: un valore fuori intervallo verrebbe scartato in silenzio da
     * AsdSettings e il promemoria sparirebbe senza avviso.
     */
    private function giorniNellIntervallo(int $minimo): \Closure
    {
        return function (string $attributo, mixed $valore, \Closure $fail) use ($minimo): void {
            if (! is_string($valore) || preg_match(self::REGEX_GIORNI, $valore) !== 1) {
                return;
            }

            foreach (preg_split('/[\s,;]+/', trim($valore), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $giorno) {
                if ((int) $giorno < $minimo || (int) $giorno > AsdSettings::GIORNI_MASSIMI_STEP) {
                    $fail('Ogni valore di :attribute deve essere tra '.$minimo.' e '.AsdSettings::GIORNI_MASSIMI_STEP.' giorni.');

                    return;
                }
            }
        };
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
            'carnet_soglia_avviso' => 'soglia dei carnet in esaurimento',
            'carnet_giorni_scadenza' => 'giorni alla scadenza dei carnet in esaurimento',
            'compensi_percentuale_avviso' => 'percentuale di avviso delle soglie',
            'familiari_modulo' => 'familiari nell\'iscrizione dal sito',
            'cf_tutore_modulo' => 'codice fiscale del tutore',
            'compensi_soglie' => 'soglie dei compensi',
            'compensi_soglie.*.etichetta' => 'nome della soglia',
            'compensi_soglie.*.importo' => 'importo della soglia',
            'firma_modulo' => 'firma nei moduli pubblici',
            'certificato_modulo' => 'certificato medico nei moduli pubblici',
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
