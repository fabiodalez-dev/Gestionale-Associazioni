<?php

namespace App\Http\Requests\Istruttori;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Soglie dei compensi degli istruttori (#103), modificabili dall'associazione.
 * Autorizzazione via IstruttorePolicy::gestisciSoglie nel controller.
 */
class SoglieCompensiRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        foreach (['soglia_contributi', 'soglia_fiscale'] as $campo) {
            if (is_string($this->input($campo))) {
                $this->merge([$campo => str_replace(',', '.', trim($this->input($campo)))]);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'soglia_contributi' => ['required', 'numeric', 'min:0', 'max:9999999.99'],
            'soglia_fiscale' => ['required', 'numeric', 'min:0', 'max:9999999.99'],
            'percentuale_avviso' => ['required', 'integer', 'min:1', 'max:100'],
        ];
    }
}
