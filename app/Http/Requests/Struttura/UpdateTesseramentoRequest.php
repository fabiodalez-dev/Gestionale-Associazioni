<?php

namespace App\Http\Requests\Struttura;

use App\Models\Tessera;
use App\Settings\TesseramentoSettings;
use Illuminate\Validation\Rule;

class UpdateTesseramentoRequest extends ConfigurazioniRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        // La stagione sportiva si sceglie in modalità ASD/SSD, e resta se già salvata (issue #83)
        $tipi = [Tessera::TIPO_SCADENZA_SOLARE, Tessera::TIPO_SCADENZA_ANNUALE, Tessera::TIPO_SCADENZA_SOCIALE];
        if ($this->associazioneCorrente()?->stagioneSceglibile()) {
            $tipi[] = Tessera::TIPO_SCADENZA_STAGIONE;
        }

        return [
            'tipo_scadenza_default' => ['required', Rule::in($tipi)],
            'giorni_notifica_scadenza' => ['required', 'integer', 'min:1', 'max:365'],
            // Con un altro tipo restano quelli salvati
            'anno_sociale_mese' => ['exclude_unless:tipo_scadenza_default,'.Tessera::TIPO_SCADENZA_SOCIALE, 'required', 'integer', 'between:1,12'],
            'anno_sociale_giorno' => ['exclude_unless:tipo_scadenza_default,'.Tessera::TIPO_SCADENZA_SOCIALE, 'required', 'integer', 'between:1,31',
                function (string $campo, mixed $giorno, \Closure $errore): void {
                    $mese = $this->integer('anno_sociale_mese');
                    if ($mese >= 1 && $mese <= 12 && ! TesseramentoSettings::inizioValido((int) $giorno, $mese)) {
                        $errore([(int) $giorno, $mese] === [29, 2]
                            ? 'Il 29 febbraio non si può scegliere: c\'è solo negli anni bisestili.'
                            : 'Questo giorno non esiste nel mese scelto.');
                    }
                }],
            'quota_giorni_ammissione' => ['sometimes', 'required', 'integer', 'between:0,365'],
            // Tutti e due o nessuno: vuoti vogliono dire fine dell'anno
            'quota_rinnovo_giorno' => ['sometimes', 'nullable', 'required_with:quota_rinnovo_mese', 'integer', 'between:1,31',
                function (string $campo, mixed $giorno, \Closure $errore): void {
                    $mese = $this->integer('quota_rinnovo_mese');
                    if (filled($giorno) && $mese >= 1 && $mese <= 12 && ! TesseramentoSettings::inizioValido((int) $giorno, $mese)) {
                        $errore([(int) $giorno, $mese] === [29, 2]
                            ? 'Il 29 febbraio non si può scegliere: c\'è solo negli anni bisestili.'
                            : 'Questo giorno non esiste nel mese scelto.');
                    }
                }],
            'quota_rinnovo_mese' => ['sometimes', 'nullable', 'required_with:quota_rinnovo_giorno', 'integer', 'between:1,12'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'anno_sociale_giorno' => 'giorno di inizio dell\'anno sociale',
            'anno_sociale_mese' => 'mese di inizio dell\'anno sociale',
            'quota_giorni_ammissione' => 'giorni per la prima quota',
            'quota_rinnovo_giorno' => 'giorno di scadenza dei rinnovi',
            'quota_rinnovo_mese' => 'mese di scadenza dei rinnovi',
        ];
    }
}
