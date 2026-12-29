<?php

namespace App\Http\Requests\AreaSoci;

use App\Services\FrontendPubblico\LinguaSito;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Il socio può modificare SOLO i recapiti (come nel legacy: telefono,
 * indirizzo, citta, cap) più la preferenza email_opt_out (miglioramento).
 * Tutto il resto (nome, cognome, email, numero socio, stato, ...) è
 * read-only lato server: qualunque altro campo inviato viene ignorato.
 */
class AggiornaProfiloRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('socio') !== null;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'telefono' => ['nullable', 'string', 'max:20'],
            'indirizzo' => ['nullable', 'string', 'max:255'],
            'citta' => ['nullable', 'string', 'max:100'],
            'cap' => ['nullable', 'string', 'regex:/^\d{5}$/'],
            'email_opt_out' => ['nullable', 'boolean'],
            'lingua' => ['nullable', Rule::in(array_keys(LinguaSito::offerte($this->user('socio')->associazione)))],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'cap.regex' => 'Il CAP deve essere composto da 5 cifre.',
        ];
    }
}
