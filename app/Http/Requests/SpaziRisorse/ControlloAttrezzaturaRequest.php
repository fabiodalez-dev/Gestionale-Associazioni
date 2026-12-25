<?php

namespace App\Http\Requests\SpaziRisorse;

use Illuminate\Foundation\Http\FormRequest;

/** Controllo periodico di un'attrezzatura, nuovo o da modificare. */
class ControlloAttrezzaturaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['costo_previsto' => $this->filled('costo_previsto') ? str_replace(',', '.', trim((string) $this->input('costo_previsto'))) : null]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'tipo' => ['required', 'string', 'max:100'],
            'ogni_mesi' => ['nullable', 'integer', 'between:1,240'],
            // Un controllo fatto una volta sola resta senza data
            'prossima_data' => [$this->isMethod('post') ? 'required' : 'nullable', 'date_format:Y-m-d', 'after:2000-01-01', 'before:2100-01-01'],
            'fornitore' => ['nullable', 'string', 'max:150'],
            'costo_previsto' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'promemoria_giorni' => ['nullable', 'integer', 'between:1,365'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'tipo' => 'controllo',
            'ogni_mesi' => 'ogni quanti mesi',
            'prossima_data' => 'prossima data',
            'costo_previsto' => 'costo previsto',
            'promemoria_giorni' => 'giorni del promemoria',
        ];
    }
}
