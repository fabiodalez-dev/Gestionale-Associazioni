<?php

namespace App\Http\Requests\Asd;

use App\Support\OraItaliana;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Acquisto di un carnet per un socio, dalla scheda del socio (modalità
 * ASD/SSD, issue #83): solo piani di tipo carnet e attivi.
 */
class CarnetRequest extends FormRequest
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
            'piano_id' => ['required', 'uuid', Rule::exists('piani_abbonamento', 'id')
                ->where('associazione_id', session('associazione_id'))
                ->where('tipo', 'carnet')
                ->where('attivo', true)
                ->whereNull('deleted_at')],
            'data_acquisto' => ['nullable', 'date', 'before_or_equal:'.OraItaliana::oggi()->toDateString()],
            'genera_quota' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'piano_id' => 'carnet',
            'data_acquisto' => 'data di acquisto',
        ];
    }
}
