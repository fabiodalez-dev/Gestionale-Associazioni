<?php

namespace App\Http\Requests\Asd;

use App\Support\OraItaliana;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Ore di un istruttore inserite a mano (modalità ASD/SSD, issue #83,
 * fase 4). Importo vuoto = calcolato dalla tariffa.
 */
class OraIstruttoreRequest extends FormRequest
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
            'data' => ['required', 'date', 'before_or_equal:'.OraItaliana::giorno()->addYear()->toDateString()],
            'ore' => ['required', 'numeric', 'min:0.25', 'max:24'],
            'corso_id' => ['nullable', 'uuid', Rule::exists('corsi', 'id')->where('associazione_id', session('associazione_id'))],
            'importo' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'note' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'data' => 'data',
            'ore' => 'ore',
            'corso_id' => 'corso',
            'importo' => 'importo',
            'note' => 'note',
        ];
    }
}
