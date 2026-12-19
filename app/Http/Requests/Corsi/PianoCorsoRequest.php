<?php

namespace App\Http\Requests\Corsi;

use App\Models\PianoCorso;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * Piano tariffario di un corso (#111): mensile, trimestrale e stagionale con
 * l'importo di ogni periodo, rateizzato con le rate (importo e scadenza).
 * Le righe di rata lasciate vuote nel modulo si ignorano. Autorizzazione via
 * CorsoPolicy nel controller.
 */
class PianoCorsoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $decimale = fn (mixed $valore) => is_string($valore) ? str_replace(',', '.', trim($valore)) : $valore;

        $rate = collect(is_array($this->input('rate')) ? $this->input('rate') : [])
            ->filter(fn ($rata) => is_array($rata) && (filled($rata['importo'] ?? null) || filled($rata['scadenza'] ?? null)))
            ->map(fn (array $rata) => ['importo' => $decimale($rata['importo'] ?? null), 'scadenza' => $rata['scadenza'] ?? null])
            ->values()
            ->all();

        $this->merge([
            'importo' => filled($this->input('importo')) ? $decimale($this->input('importo')) : null,
            'rate' => $rate,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rateizzato = $this->input('tipo') === PianoCorso::TIPO_RATEIZZATO;

        return [
            'tipo' => ['required', Rule::in(array_keys(PianoCorso::TIPI))],
            'nome' => ['nullable', 'string', 'max:100'],
            'importo' => $rateizzato ? ['nullable'] : ['required', 'numeric', 'min:0', 'max:999999.99', 'decimal:0,2'],
            'rate' => $rateizzato ? ['required', 'array', 'min:1', 'max:'.PianoCorso::MAX_RATE] : ['nullable', 'array'],
            'rate.*.importo' => $rateizzato ? ['required', 'numeric', 'min:0.01', 'max:999999.99', 'decimal:0,2'] : ['nullable'],
            'rate.*.scadenza' => $rateizzato ? ['required', 'date', 'after_or_equal:2000-01-01', 'before:2100-01-01'] : ['nullable'],
            'attivo' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'importo.required' => 'Indica l\'importo di ogni periodo.',
            'rate.required' => 'Indica almeno una rata con importo e scadenza.',
            'rate.max' => 'Un piano rateizzato ha al massimo '.PianoCorso::MAX_RATE.' rate.',
            'rate.*.importo.required' => 'Ogni rata ha un importo.',
            'rate.*.importo.min' => 'L\'importo di una rata è almeno 0,01 €.',
            'rate.*.scadenza.required' => 'Ogni rata ha una scadenza.',
            'rate.*.scadenza.date' => 'La scadenza di una rata non è una data valida.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function datiPiano(): array
    {
        $rateizzato = $this->validated('tipo') === PianoCorso::TIPO_RATEIZZATO;

        return [
            'tipo' => $this->validated('tipo'),
            'nome' => filled($this->validated('nome')) ? trim((string) $this->validated('nome')) : null,
            'importo' => $rateizzato ? null : $this->validated('importo'),
            'rate' => $rateizzato
                ? collect($this->validated('rate'))
                    ->map(fn (array $rata) => [
                        'importo' => number_format((float) $rata['importo'], 2, '.', ''),
                        'scadenza' => Carbon::parse($rata['scadenza'])->toDateString(),
                    ])
                    ->sortBy('scadenza')
                    ->values()
                    ->all()
                : null,
            'attivo' => $this->has('attivo') ? $this->boolean('attivo') : true,
        ];
    }
}
