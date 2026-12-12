<?php

namespace App\Http\Requests\Asd;

use App\Models\AffiliazioneSportiva;
use App\Models\TesseramentoSportivo;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Tesseramento sportivo di un socio (modalità ASD/SSD, issue #83): ente
 * scelto tra le affiliazioni dell'associazione oppure scritto a mano.
 * Autorizzazione nel controller (TesseramentoSportivoPolicy).
 */
class TesseramentoSportivoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'affiliazione_id' => [
                'nullable', 'uuid',
                Rule::exists('affiliazioni_sportive', 'id')->where('associazione_id', session('associazione_id')),
            ],
            'ente_nome' => ['required_without:affiliazione_id', 'nullable', 'string', 'max:150'],
            'numero_tessera' => ['nullable', 'string', 'max:50'],
            'disciplina' => ['nullable', 'string', 'max:100'],
            'qualifica_sportiva' => ['required', Rule::in(array_keys(TesseramentoSportivo::QUALIFICHE))],
            'agonista' => ['nullable', 'boolean'],
            'stagione' => ['required', 'integer', 'between:2000,2100'],
            'data_inizio' => ['nullable', 'date'],
            'data_scadenza' => ['nullable', 'date', 'after_or_equal:data_inizio'],
            'note' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * Dati pronti per il modello: ente_nome copiato dall'affiliazione scelta.
     *
     * @return array<string, mixed>
     */
    public function dati(): array
    {
        $dati = $this->validated();
        $affiliazione = filled($dati['affiliazione_id'] ?? null)
            ? AffiliazioneSportiva::query()->find($dati['affiliazione_id'])
            : null;

        $dati['affiliazione_id'] = $affiliazione?->id;
        $dati['ente_nome'] = $affiliazione?->etichetta() ?? trim((string) $dati['ente_nome']);
        $dati['agonista'] = $this->boolean('agonista');

        return $dati;
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'affiliazione_id' => 'affiliazione',
            'ente_nome' => 'ente',
            'numero_tessera' => 'numero tessera',
            'disciplina' => 'disciplina',
            'qualifica_sportiva' => 'qualifica sportiva',
            'agonista' => 'agonista',
            'stagione' => 'stagione',
            'data_inizio' => 'data di inizio',
            'data_scadenza' => 'data di scadenza',
            'note' => 'note',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'ente_nome.required_without' => 'Scegli un\'affiliazione o scrivi il nome dell\'ente.',
        ];
    }
}
