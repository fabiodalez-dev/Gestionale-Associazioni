<?php

namespace App\Http\Requests\CentriEstivi;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Periodo di un centro estivo (#112): nome, date, posti e prezzo. Che in
 * modifica i posti non scendano sotto gli iscritti attivi lo controlla il
 * controller con il centro bloccato. Autorizzazione via CentroEstivoPolicy.
 */
class PeriodoCentroEstivoRequest extends FormRequest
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
            'data_inizio' => ['required', 'date', 'after_or_equal:2000-01-01', 'before_or_equal:'.(now()->year + 2).'-12-31'],
            'data_fine' => ['required', 'date', 'after_or_equal:data_inizio', 'before_or_equal:'.(now()->year + 2).'-12-31'],
            'posti' => ['required', 'integer', 'min:1', 'max:10000'],
            'prezzo' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999.99'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'data_fine.after_or_equal' => 'La data di fine non può precedere quella di inizio.',
        ];
    }
}
