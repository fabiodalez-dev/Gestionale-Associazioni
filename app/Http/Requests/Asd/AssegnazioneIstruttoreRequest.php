<?php

namespace App\Http\Requests\Asd;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Corso assegnato a un istruttore, con tariffa e percentuale proprie
 * (modalità ASD/SSD, issue #83, fase 4). Il corso si sceglie solo alla
 * creazione dell'assegnazione.
 */
class AssegnazioneIstruttoreRequest extends FormRequest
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
            'corso_id' => [
                $this->isMethod('POST') ? 'required' : 'prohibited',
                'uuid',
                Rule::exists('corsi', 'id')->where('associazione_id', session('associazione_id'))->whereNull('deleted_at'),
            ],
            'tariffa_oraria' => ['nullable', 'numeric', 'min:0', 'max:999999.99'],
            'percentuale' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'corso_id' => 'corso',
            'tariffa_oraria' => 'tariffa del corso',
            'percentuale' => 'percentuale del corso',
        ];
    }
}
