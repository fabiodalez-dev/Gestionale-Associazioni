<?php

namespace App\Http\Requests\Asd;

use App\Services\EventiVita\SerieEventiService;
use App\Support\OraItaliana;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;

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
            'fino_al' => ['required', 'date', 'before_or_equal:'.OraItaliana::giorno()->addYears(2)->toDateString(), $this->lezioniNelLimite(...)],
            'luogo' => ['nullable', 'string', 'max:255'],
            // Istruttore della serie (fase 4): solo tra quelli assegnati al corso
            'istruttore_id' => ['nullable', 'uuid'],
        ];
    }

    /**
     * Si confrontano i giorni, non gli orari: la serie può finire il giorno
     * della prima lezione (una lezione sola). E non oltre MAX_OCCORRENZE
     * lezioni settimanali: il servizio non ne genererebbe di più, e le
     * ultime settimane resterebbero fuori senza avviso.
     */
    private function lezioniNelLimite(string $attribute, mixed $value, Closure $fail): void
    {
        try {
            $prima = Carbon::parse((string) $this->input('prima_lezione'))->startOfDay();
            $fine = Carbon::parse((string) $value)->startOfDay();
        } catch (\Throwable) {
            return;
        }

        if ($fine->lt($prima)) {
            $fail('L\'ultima data non può essere prima della prima lezione.');

            return;
        }

        if (intdiv((int) $prima->diffInDays($fine), 7) + 1 > SerieEventiService::MAX_OCCORRENZE) {
            $fail('Si possono generare al massimo '.SerieEventiService::MAX_OCCORRENZE.' lezioni settimanali: scegli un\'ultima data più vicina.');
        }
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
