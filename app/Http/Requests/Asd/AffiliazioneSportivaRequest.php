<?php

namespace App\Http\Requests\Asd;

use App\Http\Requests\Struttura\ConfigurazioniRequest;
use App\Models\AffiliazioneSportiva;
use Illuminate\Validation\Rule;

/**
 * Affiliazione sportiva dalla configurazione "Modalità ASD/SSD" (issue #83):
 * solo chi gestisce le configurazioni dell'associazione.
 */
class AffiliazioneSportivaRequest extends ConfigurazioniRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'tipo' => ['required', Rule::in(array_keys(AffiliazioneSportiva::TIPI))],
            'nome' => ['required', 'string', 'max:150'],
            'sigla' => ['nullable', 'string', 'max:20'],
            'codice_affiliazione' => ['nullable', 'string', 'max:50'],
            'attiva' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'tipo' => 'tipo di ente',
            'nome' => 'nome',
            'sigla' => 'sigla',
            'codice_affiliazione' => 'codice di affiliazione',
            'attiva' => 'attiva',
        ];
    }
}
