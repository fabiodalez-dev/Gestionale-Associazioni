<?php

namespace App\Http\Requests\Asd;

use App\Support\OraItaliana;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Periodo del compenso da liquidare (modalità ASD/SSD, issue #83, fase 4).
 */
class LiquidaCompensoRequest extends FormRequest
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
            'periodo_dal' => ['required', 'date'],
            'periodo_al' => ['required', 'date', 'after_or_equal:periodo_dal', 'before_or_equal:'.OraItaliana::giorno()->addYear()->toDateString()],
            'note' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'periodo_dal' => 'inizio del periodo',
            'periodo_al' => 'fine del periodo',
            'note' => 'note',
        ];
    }
}
