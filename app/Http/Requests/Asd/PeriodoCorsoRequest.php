<?php

namespace App\Http\Requests\Asd;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Periodo datato di un centro estivo (modalità ASD/SSD, issue #83): nome,
 * date, prezzo e posti (vuoti = illimitati).
 */
class PeriodoCorsoRequest extends FormRequest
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
            'data_inizio' => ['required', 'date'],
            'data_fine' => ['required', 'date', 'after_or_equal:data_inizio'],
            'prezzo' => ['required', 'numeric', 'min:0', 'max:99999.99'],
            'posti' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ];
    }

    /**
     * @return array{nome: string, data_inizio: string, data_fine: string, prezzo: float, posti: int|null}
     */
    public function dati(): array
    {
        return [
            'nome' => trim((string) $this->validated('nome')),
            'data_inizio' => (string) $this->validated('data_inizio'),
            'data_fine' => (string) $this->validated('data_fine'),
            'prezzo' => round((float) $this->validated('prezzo'), 2),
            'posti' => filled($this->validated('posti')) ? (int) $this->validated('posti') : null,
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'nome' => 'nome del periodo',
            'data_inizio' => 'inizio',
            'data_fine' => 'fine',
            'prezzo' => 'prezzo',
            'posti' => 'posti',
        ];
    }
}
