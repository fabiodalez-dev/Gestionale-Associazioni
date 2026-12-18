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
        return [
            'tipo_scadenza_default' => ['required', Rule::in(Tessera::TIPI_SCADENZA)],
            'giorni_notifica_scadenza' => ['required', 'integer', 'min:1', 'max:365'],
            // Mese di inizio della stagione sportiva: si salva anche con gli
            // altri tipi, così resta pronto se si passa alla stagione
            'mese_inizio_stagione' => ['nullable', 'integer', 'between:1,12'],
        ];
    }
}
