<?php

namespace App\Http\Requests\CentriEstivi;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Creazione e modifica di un centro estivo (#112).
 * Autorizzazione via CentroEstivoPolicy nel controller.
 */
class CentroEstivoRequest extends FormRequest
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
            'anno' => ['required', 'integer', 'min:2000', 'max:'.(now()->year + 2)],
            'descrizione' => ['nullable', 'string', 'max:5000'],
            'attivo' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function datiCentro(): array
    {
        return [
            'nome' => trim((string) $this->validated('nome')),
            'anno' => (int) $this->validated('anno'),
            'descrizione' => filled($this->validated('descrizione')) ? trim((string) $this->validated('descrizione')) : null,
            'attivo' => $this->boolean('attivo'),
        ];
    }
}
