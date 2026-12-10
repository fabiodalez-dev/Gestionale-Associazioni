<?php

namespace App\Http\Requests\Asd;

use App\Models\Corso;
use App\Settings\AsdFiscoSettings;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Corso o centro estivo (modalità ASD/SSD, issue #83). Autorizzazione nel
 * controller (CorsoPolicy).
 */
class CorsoRequest extends FormRequest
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
            'nome' => ['required', 'string', 'max:150'],
            'descrizione' => ['nullable', 'string', 'max:5000'],
            'tipo' => ['required', Rule::in(array_keys(Corso::TIPI))],
            'disciplina' => ['nullable', 'string', 'max:100'],
            'sede_id' => ['nullable', 'uuid', Rule::exists('sedi', 'id')->where('associazione_id', session('associazione_id'))],
            'stagione' => ['nullable', 'integer', 'between:2000,2100'],
            'data_inizio' => ['nullable', 'date'],
            'data_fine' => ['nullable', 'date', 'after_or_equal:data_inizio'],
            'capienza' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'eta_min' => ['nullable', 'integer', 'min:0', 'max:120'],
            'eta_max' => ['nullable', 'integer', 'min:0', 'max:120', 'gte:eta_min'],
            'certificato_richiesto' => ['required', Rule::in(array_keys(Corso::CERTIFICATI))],
            'stato' => ['required', Rule::in(array_keys(Corso::STATI))],
            // Natura fiscale (fase 6): assente nei form precedenti, resta quella salvata
            'natura' => ['sometimes', Rule::in(array_keys(AsdFiscoSettings::NATURE))],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'nome' => 'nome',
            'descrizione' => 'descrizione',
            'tipo' => 'tipo',
            'disciplina' => 'disciplina',
            'sede_id' => 'sede',
            'stagione' => 'stagione',
            'data_inizio' => 'data di inizio',
            'data_fine' => 'data di fine',
            'capienza' => 'capienza',
            'eta_min' => 'età minima',
            'eta_max' => 'età massima',
            'certificato_richiesto' => 'certificato richiesto',
            'stato' => 'stato',
            'natura' => 'natura fiscale',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'eta_max.gte' => 'L\'età massima non può essere minore di quella minima.',
        ];
    }
}
