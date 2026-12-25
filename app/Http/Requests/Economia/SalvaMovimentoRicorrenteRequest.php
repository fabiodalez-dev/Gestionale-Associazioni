<?php

namespace App\Http\Requests\Economia;

use App\Models\CategoriaMovimento;
use App\Models\MovimentoRicorrente;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * Movimento ricorrente: stesse regole di un movimento scritto a mano, più il
 * calendario. Entrata o uscita lo dice la categoria.
 */
class SalvaMovimentoRicorrenteRequest extends SalvaMovimentoRequest
{
    protected function prepareForValidation(): void
    {
        $categoria = $this->input('categoria_id');
        $this->merge(['tipo' => is_string($categoria) ? CategoriaMovimento::query()->whereKey($categoria)->value('tipo') : null]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        // Una voce si può chiudere prima della prossima data, e una finita si può ancora correggere
        $finita = $this->route('ricorrente') instanceof MovimentoRicorrente && is_string($this->input('fino_al')) && is_string($this->input('prossima'))
            && $this->filled('fino_al') && $this->input('fino_al') < $this->input('prossima');

        return [
            // Se la categoria non è valida l'errore lo dà la categoria
            'tipo' => ['nullable'],
            'descrizione' => ['required', 'string', 'max:200'],
            'importo' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:99999999.99'],
            'ogni_mesi' => ['required', 'integer', Rule::in(array_keys(MovimentoRicorrente::CADENZE))],
            // Una data lontana riempirebbe la prima nota di arretrati
            'prossima' => ['required', 'date_format:Y-m-d', 'before:2100-01-01', ...($finita ? [] : ['after_or_equal:'.now('Europe/Rome')->subMonthNoOverflow()->toDateString()])],
            'fino_al' => ['nullable', 'date_format:Y-m-d', 'before:2100-01-01', ...($finita ? [] : ['after_or_equal:prossima'])],
        ] + Arr::except(parent::rules(), ['data', 'file', 'file.*']);
    }

    /**
     * @return array<string, mixed>
     */
    public function dati(?MovimentoRicorrente $voce = null): array
    {
        $prossima = Carbon::parse((string) $this->validated('prossima'));
        $giorno = $prossima->day;
        if ($this->boolean('fine_mese')) {
            $giorno = 31;
            $prossima = $prossima->endOfMonth();
        } elseif ($voce !== null && $voce->giorno < 31 && $voce->prossimaUtile()->isSameDay($prossima)) {
            // Data non toccata: il 30 fermo al 28 febbraio resta un 30
            $giorno = $voce->giorno;
        }

        return ['prossima' => $prossima->toDateString(), 'giorno' => $giorno, 'attivo' => $voce === null || $this->boolean('attivo'), 'automatico' => $this->boolean('automatico')]
            + $this->validated();
    }

    public function attributes(): array
    {
        return ['prossima' => 'prima data', 'fino_al' => 'fine', 'ogni_mesi' => 'cadenza'] + parent::attributes();
    }

    public function messages(): array
    {
        return [
            'prossima.after_or_equal' => 'La data non può essere più vecchia di un mese: i movimenti precedenti si scrivono in prima nota.',
            'fino_al.after_or_equal' => 'La fine non può venire prima della prossima data.',
        ] + parent::messages();
    }
}
