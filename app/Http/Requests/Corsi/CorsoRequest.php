<?php

namespace App\Http\Requests\Corsi;

use App\Models\Corso;
use App\Models\Evento;
use App\Models\Istruttore;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Creazione e modifica di un corso (#111). La stagione si scrive come
 * 2026/2027 (o solo l'anno); il periodo del corso dura al massimo due anni,
 * così un piano mensile non genera centinaia di quote. Istruttore e serie di
 * eventi devono essere dell'associazione. Autorizzazione via CorsoPolicy nel
 * controller.
 */
class CorsoRequest extends FormRequest
{
    /** Durata massima del periodo del corso, in mesi. */
    public const MESI_MASSIMI = 24;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $stagione = $this->input('stagione');

        $this->merge([
            'stagione' => is_string($stagione) ? preg_replace('/\s*[\/\-]\s*/', '/', trim($stagione)) : $stagione,
            'istruttore_id' => filled($this->input('istruttore_id')) ? $this->input('istruttore_id') : null,
            'serie_id' => filled($this->input('serie_id')) ? $this->input('serie_id') : null,
            'posti_massimi' => filled($this->input('posti_massimi')) ? $this->input('posti_massimi') : null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $corso = $this->route('corso');
        $serie = ['nullable', 'uuid'];

        // In modifica la serie già del corso resta valida anche se i suoi
        // eventi sono stati eliminati
        if (! $corso instanceof Corso || $corso->serie_id === null || $this->input('serie_id') !== $corso->serie_id) {
            $serie[] = Rule::exists((new Evento)->getTable(), 'serie_id')
                ->where('associazione_id', Evento::currentAssociazioneId())
                ->whereNull('deleted_at');
        }

        return [
            'nome' => ['required', 'string', 'max:150'],
            'disciplina' => ['required', 'string', 'max:150'],
            'stagione' => ['required', 'string', 'max:20', 'regex:/^\d{4}(\/\d{4})?$/'],
            'data_inizio' => ['required', 'date', 'after_or_equal:2000-01-01', 'before:2100-01-01'],
            'data_fine' => ['required', 'date', 'after_or_equal:data_inizio', 'before:2100-01-01'],
            'istruttore_id' => ['nullable', 'uuid', Rule::exists((new Istruttore)->getTable(), 'id')
                ->where('associazione_id', Istruttore::currentAssociazioneId())],
            'serie_id' => $serie,
            'posti_massimi' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'descrizione' => ['nullable', 'string', 'max:5000'],
            'attivo' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'stagione.regex' => 'Scrivi la stagione come 2026/2027, oppure solo l\'anno.',
            'data_fine.after_or_equal' => 'La fine del corso non può precedere l\'inizio.',
            'istruttore_id.exists' => 'L\'istruttore selezionato non è valido.',
            'serie_id.exists' => 'La serie di eventi selezionata non è valida.',
            'posti_massimi.min' => 'Indica almeno un posto, oppure lascia vuoto per non porre limiti.',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'data_inizio' => 'inizio del corso',
            'data_fine' => 'fine del corso',
            'posti_massimi' => 'posti',
            'serie_id' => 'serie di eventi',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v): void {
            if ($v->errors()->isNotEmpty()) {
                return;
            }

            $inizio = Carbon::parse((string) $this->input('data_inizio'));
            $fine = Carbon::parse((string) $this->input('data_fine'));
            if ($fine->gt($inizio->copy()->addMonthsNoOverflow(self::MESI_MASSIMI))) {
                $v->errors()->add('data_fine', 'Il corso può durare al massimo '.self::MESI_MASSIMI.' mesi.');
            }

            $corso = $this->route('corso');
            $posti = $this->input('posti_massimi');
            if ($corso instanceof Corso && $posti !== null) {
                $iscritti = $corso->iscrizioniAttive()->count();
                if ((int) $posti < $iscritti) {
                    $v->errors()->add('posti_massimi', "Il corso ha già {$iscritti} iscritti: i posti non possono essere meno.");
                }
            }
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function datiCorso(): array
    {
        $testo = fn (string $campo) => filled($this->validated($campo)) ? trim((string) $this->validated($campo)) : null;

        return [
            'nome' => $testo('nome'),
            'disciplina' => $testo('disciplina'),
            'stagione' => $this->validated('stagione'),
            'data_inizio' => $this->validated('data_inizio'),
            'data_fine' => $this->validated('data_fine'),
            'istruttore_id' => $this->validated('istruttore_id'),
            'serie_id' => $this->validated('serie_id'),
            'posti_massimi' => $this->validated('posti_massimi') !== null ? (int) $this->validated('posti_massimi') : null,
            'descrizione' => $testo('descrizione'),
            'attivo' => $this->boolean('attivo'),
        ];
    }
}
