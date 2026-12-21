<?php

namespace App\Http\Requests\Asd;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Servizio opzionale di un corso (modalità ASD/SSD, issue #83, fase 7):
 * nome, prezzo, se vale per ogni periodo e se è proposto alle iscrizioni.
 */
class ServizioCorsoRequest extends FormRequest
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
            'prezzo' => ['required', 'numeric', 'min:0', 'max:99999.99'],
            'per_periodo' => ['nullable', 'boolean'],
            'attivo' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array{nome: string, prezzo: float, per_periodo: bool, attivo: bool}
     */
    public function dati(): array
    {
        return [
            'nome' => trim((string) $this->validated('nome')),
            'prezzo' => round((float) $this->validated('prezzo'), 2),
            'per_periodo' => $this->boolean('per_periodo'),
            'attivo' => $this->boolean('attivo', true),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'nome' => 'nome del servizio',
            'prezzo' => 'prezzo',
        ];
    }
}
