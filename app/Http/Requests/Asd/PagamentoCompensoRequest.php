<?php

namespace App\Http\Requests\Asd;

use App\Models\CompensoIstruttore;
use App\Support\OraItaliana;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Pagamento di un compenso (modalità ASD/SSD, issue #83, fase 4): genera
 * l'uscita in prima nota.
 */
class PagamentoCompensoRequest extends FormRequest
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
            'data_pagamento' => ['required', 'date', 'before_or_equal:'.OraItaliana::giorno()->addDays(31)->toDateString()],
            'metodo' => ['nullable', Rule::in(array_keys(CompensoIstruttore::METODI))],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'data_pagamento' => 'data di pagamento',
            'metodo' => 'metodo',
        ];
    }
}
