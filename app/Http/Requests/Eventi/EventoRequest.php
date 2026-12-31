<?php

namespace App\Http\Requests\Eventi;

use App\Http\Requests\Concerns\CoordinateRitrovo;
use App\Http\Requests\Concerns\CopertinaDaModulo;
use App\Http\Requests\Concerns\SchedaUscita;
use App\Models\Evento;
use App\Models\Progetto;
use App\Models\Spazio;
use App\Rules\SedeNelPerimetro;
use App\Services\Prenotazioni\CapienzaEventoService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Validazione creazione/modifica evento, inclusa la sezione
 * "Pubblicazione frontend" (docs/PIANO-PRENOTAZIONI.md, sezione Admin).
 *
 * Regola chiave: in modifica la capienza non è riducibile sotto i posti
 * già occupati (SUM(posti) delle prenotazioni confermate + riservate).
 */
class EventoRequest extends FormRequest
{
    use CoordinateRitrovo;
    use CopertinaDaModulo;
    use SchedaUscita;

    public function authorize(): bool
    {
        // EventoPolicy, prima di elaborare l'immagine di copertina
        $evento = $this->route('evento');

        return $this->user()?->can($evento instanceof Evento ? 'update' : 'create', $evento instanceof Evento ? $evento : Evento::class) ?? false;
    }

    /**
     * Default per i campi di pubblicazione quando il form non li invia
     * (compatibilità con i client legacy che postano solo i campi base):
     * in modifica vale il valore corrente dell'evento (nessun reset
     * involontario, es. pubblicato → bozza), in creazione il default.
     */
    protected function prepareForValidation(): void
    {
        $this->preparaCoordinate();
        $this->preparaSchedaUscita();
        $evento = $this->route('evento');
        $evento = $evento instanceof Evento ? $evento : null;

        $this->merge([
            'stato_pubblicazione' => $this->filled('stato_pubblicazione')
                ? $this->input('stato_pubblicazione')
                : ($evento->stato_pubblicazione ?? Evento::STATO_BOZZA),
            // Prezzo: accetta la virgola decimale italiana
            'prezzo' => $this->filled('prezzo')
                ? str_replace(',', '.', trim((string) $this->input('prezzo')))
                : ($evento->prezzo ?? 0),
            'max_posti_per_prenotazione' => $this->filled('max_posti_per_prenotazione')
                ? $this->input('max_posti_per_prenotazione')
                : ($evento->max_posti_per_prenotazione ?? 4),
            'annullamento_entro_ore' => $this->filled('annullamento_entro_ore')
                ? $this->input('annullamento_entro_ore')
                : ($evento->annullamento_entro_ore ?? 24),
            // Checkbox: presente nel form (hidden 0 + checkbox 1); default se assente
            'lista_attesa_attiva' => $this->has('lista_attesa_attiva')
                ? $this->boolean('lista_attesa_attiva')
                : ($evento->lista_attesa_attiva ?? true),
            'iscrizioni_aperte' => $this->has('iscrizioni_aperte')
                ? $this->boolean('iscrizioni_aperte')
                : ($evento->iscrizioni_aperte ?? true),
            'richiede_approvazione' => $this->has('richiede_approvazione')
                ? $this->boolean('richiede_approvazione')
                : ($evento->richiede_approvazione ?? false),
            // f.10 piano Vita sociale: evento riservato ai soci attivi
            'solo_soci' => $this->has('solo_soci')
                ? $this->boolean('solo_soci')
                : ($evento->solo_soci ?? false),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'titolo' => ['required', 'string', 'max:255'],
            'data_evento' => ['required', 'date'],
            'data_fine' => ['nullable', 'date', 'after_or_equal:data_evento'],
            'luogo' => ['nullable', 'string', 'max:255'],
            ...$this->regoleCoordinate(),
            ...$this->regoleSchedaUscita(),
            // Sede vuota = evento di tutta l'associazione (non per gli utenti limitati a una sede)
            'sede_id' => SedeNelPerimetro::regole(Evento::currentAssociazioneId()),
            'descrizione' => ['nullable', 'string'],

            // Sezione "Pubblicazione frontend"
            'stato_pubblicazione' => ['required', Rule::in(Evento::STATI_PUBBLICAZIONE)],
            'capienza' => ['nullable', 'integer', 'min:1', 'max:4294967295'],
            'prezzo' => ['required', 'numeric', 'min:0', 'max:99999999.99'],
            'iscrizioni_dal' => ['nullable', 'date'],
            'iscrizioni_al' => ['nullable', 'date'],
            'max_posti_per_prenotazione' => ['required', 'integer', 'min:1', 'max:255'],
            'lista_attesa_attiva' => ['required', 'boolean'],
            'iscrizioni_aperte' => ['required', 'boolean'],
            'richiede_approvazione' => ['required', 'boolean'],
            'annullamento_entro_ore' => ['required', 'integer', 'min:0', 'max:65535'],
            'solo_soci' => ['required', 'boolean'],
            // Acconto vuoto = si paga tutto alla prenotazione
            'acconto_percentuale' => ['sometimes', 'nullable', 'integer', 'between:1,99'],
            'saldo_giorni_prima' => ['sometimes', 'required', 'integer', 'between:0,365'],
            'acconto_rimborsabile' => ['sometimes', 'boolean'],
            ...$this->regoleCopertina(),
            // f.11 piano "Organizzazione 3": spazio dell'evento (opzionale).
            // exists scopato sul tenant (Spazio ha il global scope). Il conflitto
            // con prenotazioni/altri eventi è solo un warning NON bloccante,
            // calcolato nel controller dopo il salvataggio.
            'spazio_id' => [
                'nullable',
                'uuid',
                Rule::exists((new Spazio)->getTable(), 'id')
                    ->where('associazione_id', Evento::currentAssociazioneId()),
            ],
            // f.14 piano "Organizzazione 3": progetto a cui l'evento contribuisce
            // (opzionale). exists scopato sul tenant (Progetto ha il global scope).
            'progetto_id' => [
                'nullable',
                'uuid',
                Rule::exists((new Progetto)->getTable(), 'id')
                    ->where('associazione_id', Evento::currentAssociazioneId()),
            ],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $this->validaFinestraIscrizioni($validator);
            $this->validaCapienzaNonRiducibile($validator);
        });
    }

    /**
     * iscrizioni_al non può precedere iscrizioni_dal (controllo manuale:
     * after_or_equal fallirebbe quando iscrizioni_dal è vuoto).
     */
    protected function validaFinestraIscrizioni(Validator $validator): void
    {
        $dal = $this->date('iscrizioni_dal');
        $al = $this->date('iscrizioni_al');

        if ($dal !== null && $al !== null && $al->lessThan($dal)) {
            $validator->errors()->add(
                'iscrizioni_al',
                'La chiusura iscrizioni non può precedere l\'apertura.'
            );
        }
    }

    /**
     * In modifica la capienza non può scendere sotto i posti già occupati
     * da prenotazioni confermate o in attesa di pagamento (posti riservati).
     * Una capienza invariata (o aumentata) resta ammessa anche se i posti
     * occupati la superano già.
     *
     * Primo controllo, fuori dal lock: il salvataggio lo ripete sotto il
     * mutex per-evento (CapienzaEventoService::aggiornaEvento).
     */
    protected function validaCapienzaNonRiducibile(Validator $validator): void
    {
        $evento = $this->route('evento');

        if (! $evento instanceof Evento) {
            return; // creazione: nessuna prenotazione esistente
        }

        // Stesso parsing della regola integer (es. "+1" vale 1): con
        // ctype_digit valori come "+1" saltavano il controllo dei posti
        $capienza = CapienzaEventoService::capienzaRichiesta($this->input('capienza'));

        if ($capienza === null) {
            return; // illimitata o già segnalata dalla regola integer/min
        }

        $errore = CapienzaEventoService::errore($evento, $capienza);

        if ($errore !== null) {
            $validator->errors()->add('capienza', $errore);
        }
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'titolo' => 'titolo',
            'data_evento' => 'data e ora',
            'data_fine' => 'data fine',
            'luogo' => 'luogo',
            'descrizione' => 'descrizione',
            'stato_pubblicazione' => 'stato pubblicazione',
            'capienza' => 'capienza',
            'prezzo' => 'prezzo',
            'iscrizioni_dal' => 'apertura iscrizioni',
            'iscrizioni_al' => 'chiusura iscrizioni',
            'max_posti_per_prenotazione' => 'posti massimi per prenotazione',
            'lista_attesa_attiva' => 'lista d\'attesa',
            'iscrizioni_aperte' => 'iscrizioni aperte',
            'richiede_approvazione' => 'approvazione richiesta',
            'annullamento_entro_ore' => 'annullamento entro (ore)',
            'solo_soci' => 'riservato ai soci',
            'copertina' => 'immagine di copertina',
            ...$this->nomiSchedaUscita(),
        ];
    }
}
