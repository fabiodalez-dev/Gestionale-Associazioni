<?php

namespace App\Http\Requests\Asd;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Rettifica manuale degli ingressi di un carnet (modalità ASD/SSD, issue
 * #83): quantità con segno e motivo obbligatorio.
 */
class RettificaCarnetRequest extends FormRequest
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
            'quantita' => ['required', 'integer', 'between:-1000,1000', 'not_in:0'],
            'nota' => ['required', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'quantita' => 'ingressi',
            'nota' => 'motivo',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'quantita.not_in' => 'Indica quanti ingressi aggiungere (numero positivo) o togliere (negativo).',
        ];
    }
}
