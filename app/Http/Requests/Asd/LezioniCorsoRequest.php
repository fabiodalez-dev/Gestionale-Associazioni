<?php

namespace App\Http\Requests\Asd;

use App\Services\EventiVita\SerieEventiService;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Generazione delle lezioni settimanali di un corso (modalità ASD/SSD,
 * issue #83): prima lezione con data e ora, ora di fine, ultima data.
 */
class LezioniCorsoRequest extends FormRequest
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
            'prima_lezione' => ['required', 'date'],
            'ora_fine' => ['required', 'date_format:H:i'],
            'fino_al' => ['required', 'date', 'after_or_equal:prima_lezione', 'before_or_equal:'.now()->addYears(2)->toDateString()],
            'luogo' => ['nullable', 'string', 'max:255'],
            // Istruttore della serie (fase 4): solo tra quelli assegnati al corso
            'istruttore_id' => ['nullable', 'uuid'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'prima_lezione' => 'prima lezione',
            'ora_fine' => 'ora di fine',
            'fino_al' => 'ultima data',
            'luogo' => 'luogo',
            'istruttore_id' => 'istruttore',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'fino_al.before_or_equal' => 'Si possono generare al massimo '.SerieEventiService::MAX_OCCORRENZE.' lezioni entro due anni.',
        ];
    }
}
