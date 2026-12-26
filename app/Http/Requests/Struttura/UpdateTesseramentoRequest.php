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
        ];
    }
}
