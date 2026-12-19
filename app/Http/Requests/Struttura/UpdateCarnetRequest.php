<?php

namespace App\Http\Requests\Struttura;

use App\Settings\CarnetSettings;

/** Soglie dei carnet in esaurimento (#115). */
class UpdateCarnetRequest extends ConfigurazioniRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'soglia_ingressi' => ['required', 'integer', 'min:0', 'max:'.CarnetSettings::SOGLIA_INGRESSI_MAX],
            'giorni_scadenza' => ['required', 'integer', 'min:0', 'max:'.CarnetSettings::GIORNI_SCADENZA_MAX],
        ];
    }

    public function attributes(): array
    {
        return [
            'soglia_ingressi' => 'ingressi rimasti',
            'giorni_scadenza' => 'giorni alla scadenza',
        ];
    }
}
