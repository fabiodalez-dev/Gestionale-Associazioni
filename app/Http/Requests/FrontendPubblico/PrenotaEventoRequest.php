<?php

namespace App\Http\Requests\FrontendPubblico;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Prenotazione di un evento dal frontend pubblico (guard 'account').
 *
 * Qui solo la forma del payload: il limite max_posti_per_prenotazione,
 * la finestra iscrizioni e la capienza dipendono dall'evento e vengono
 * verificati DENTRO il mutex per-evento da PrenotazioneService.
 */
class PrenotaEventoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('account') !== null;
    }

    /** Il tutore prenota sempre un solo posto, quello del minore: il modulo non lo chiede. */
    protected function prepareForValidation(): void
    {
        if ($this->route('tutela') !== null) {
            $this->merge(['posti' => 1]);
        }
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            // Con le tariffe i posti sono la somma delle quantità
            'posti' => ['required_without:tariffe', 'integer', 'min:1', 'max:255'],
            'tariffe' => ['array', 'max:50'],
            'tariffe.*' => ['nullable', 'integer', 'between:0,255'],
        ];
    }

    /** @return array<string, int> */
    public function tariffe(): array
    {
        return array_map(intval(...), $this->validated('tariffe') ?? []);
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'posti' => __('posti'),
        ];
    }
}
