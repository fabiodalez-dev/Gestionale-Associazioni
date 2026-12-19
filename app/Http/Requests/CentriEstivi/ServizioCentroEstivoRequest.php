<?php

namespace App\Http\Requests\CentriEstivi;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Servizio opzionale di un centro estivo (#112): prezzo per ogni periodo
 * scelto oppure una tantum. Autorizzazione via CentroEstivoPolicy nel controller.
 */
class ServizioCentroEstivoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'prezzo' => is_string($this->input('prezzo')) ? str_replace(',', '.', trim($this->input('prezzo'))) : $this->input('prezzo'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'nome' => ['required', 'string', 'max:100'],
            'descrizione' => ['nullable', 'string', 'max:255'],
            'prezzo' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999.99'],
            'per_periodo' => ['required', 'boolean'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function datiServizio(): array
    {
        return [
            'nome' => trim((string) $this->validated('nome')),
            'descrizione' => filled($this->validated('descrizione')) ? trim((string) $this->validated('descrizione')) : null,
            'prezzo' => $this->validated('prezzo'),
            'per_periodo' => $this->boolean('per_periodo'),
        ];
    }
}
