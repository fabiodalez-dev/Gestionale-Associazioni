<?php

namespace App\Http\Requests\Asd;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Lezioni svolte da registrare come ore dell'istruttore (modalità ASD/SSD,
 * issue #83, fase 4): il servizio tiene solo quelle proposte.
 */
class RegistraLezioniIstruttoreRequest extends FormRequest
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
            'lezioni' => ['required', 'array', 'min:1', 'max:200'],
            'lezioni.*' => ['uuid'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'lezioni.required' => 'Scegli almeno una lezione.',
        ];
    }
}
