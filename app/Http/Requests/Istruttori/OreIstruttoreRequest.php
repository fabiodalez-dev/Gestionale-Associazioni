<?php

namespace App\Http\Requests\Istruttori;

use App\Models\Evento;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Riga del registro ore di un istruttore (#103). La tariffa è facoltativa:
 * vuota, alla creazione si applica quella attuale dell'istruttore.
 * Autorizzazione via IstruttorePolicy::registraOre nel controller.
 */
class OreIstruttoreRequest extends FormRequest
{
    /** Primo anno accettato per la data di una riga (e mostrato nella scheda). */
    public const PRIMO_ANNO = 2000;

    /** Ultimo anno accettato: il prossimo, per le attività già programmate. */
    public static function ultimoAnno(): int
    {
        return now()->year + 1;
    }

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $decimale = fn (mixed $valore) => is_string($valore) ? str_replace(',', '.', trim($valore)) : $valore;

        $this->merge([
            'ore' => $decimale($this->input('ore')),
            'tariffa_oraria' => $decimale($this->input('tariffa_oraria')),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // Solo gli anni che la scheda dell'istruttore sa mostrare
            'data' => ['required', 'date', 'after_or_equal:'.self::PRIMO_ANNO.'-01-01', 'before_or_equal:'.self::ultimoAnno().'-12-31'],
            // Due decimali come le colonne: 0,001 ore diventerebbe 0,00 sulla riga
            'ore' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:24'],
            'tariffa_oraria' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:999999.99'],
            'evento_id' => ['nullable', 'uuid'],
            'descrizione' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'ore.gt' => 'Le ore devono essere più di zero.',
            'ore.max' => 'Al massimo 24 ore in una riga.',
            'ore.decimal' => 'Le ore ammettono al massimo due decimali.',
            'tariffa_oraria.decimal' => 'La tariffa ammette al massimo due decimali.',
            'data.after_or_equal' => 'La data non può essere precedente al '.self::PRIMO_ANNO.'.',
            'data.before_or_equal' => 'La data non può essere successiva al '.self::ultimoAnno().'.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v) {
            if ($v->errors()->isNotEmpty() || blank($this->input('evento_id'))) {
                return;
            }

            if (! Evento::query()->whereKey($this->input('evento_id'))->exists()) {
                $v->errors()->add('evento_id', 'L\'evento selezionato non è valido.');
            }
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function datiRiga(string $tariffaPredefinita): array
    {
        $tariffa = $this->validated('tariffa_oraria');

        return [
            'data' => $this->validated('data'),
            'ore' => $this->validated('ore'),
            'tariffa_oraria' => filled($tariffa) ? $tariffa : $tariffaPredefinita,
            'evento_id' => $this->validated('evento_id') ?: null,
            'descrizione' => filled($this->validated('descrizione')) ? trim((string) $this->validated('descrizione')) : null,
        ];
    }
}
