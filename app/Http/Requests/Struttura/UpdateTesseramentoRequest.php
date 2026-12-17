<?php

namespace App\Http\Requests\Struttura;

use App\Models\Tessera;
use Illuminate\Validation\Rule;

class UpdateTesseramentoRequest extends ConfigurazioniRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        // La stagione sportiva si sceglie in modalità ASD/SSD, e resta se già salvata (issue #83)
        $tipi = [Tessera::TIPO_SCADENZA_SOLARE, Tessera::TIPO_SCADENZA_ANNUALE];
        if ($this->associazioneCorrente()?->stagioneSceglibile()) {
            $tipi[] = Tessera::TIPO_SCADENZA_STAGIONE;
        }

        return [
            'tipo_scadenza_default' => ['required', Rule::in($tipi)],
            'giorni_notifica_scadenza' => ['required', 'integer', 'min:1', 'max:365'],
        ];
    }
}
