<?php

namespace App\Http\Requests\SpaziRisorse;

use App\Models\PrenotazioneSpazio;
use App\Models\Spazio;
use App\Services\SpaziRisorse\DisponibilitaSpazio;
use App\Support\OraItaliana;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Validator;

/**
 * Validazione prenotazione interna di uno spazio (f.8 piano "Organizzazione 3").
 *
 * Regola chiave: rilevazione conflitti di overlap sullo stesso spazio
 * (scopeInConflittoCon del modello) — bloccante, con indicazione della
 * prenotazione esistente in conflitto.
 */
class PrenotazioneSpazioRequest extends FormRequest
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
            'spazio_id' => [
                'required',
                'uuid',
                // Solo spazi visibili all'utente: la query Eloquent applica lo scope del
                // tenant e quello della sede (Rule::exists li ignorerebbe entrambi)
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (! Spazio::query()->whereKey($value)->exists()) {
                        $fail(__('validation.exists', ['attribute' => $attribute]));
                    }
                },
            ],
            'titolo' => ['required', 'string', 'max:200'],
            // Intervallo limitato: dal entro due anni da oggi, al entro
            // DURATA_MASSIMA_GIORNI da dal (il controllo chiusure scorre i giorni)
            'dal' => ['required', 'date', 'after_or_equal:'.OraItaliana::giorno()->subYears(2)->toDateString(), 'before_or_equal:'.OraItaliana::giorno()->addYears(2)->toDateString()],
            'al' => ['required', 'date', 'after:dal', $this->alEntroDurataMassima(...)],
            'note' => ['nullable', 'string', 'max:5000'],
        ];
    }

    /** Al non oltre DURATA_MASSIMA_GIORNI dopo dal. */
    private function alEntroDurataMassima(string $attribute, mixed $value, \Closure $fail): void
    {
        $dal = strtotime((string) $this->input('dal'));
        $al = strtotime((string) $value);
        if ($dal === false || $al === false) {
            return;
        }

        if ($al - $dal > DisponibilitaSpazio::DURATA_MASSIMA_GIORNI * 86400) {
            $fail(sprintf('La prenotazione non può durare più di %d giorni.', DisponibilitaSpazio::DURATA_MASSIMA_GIORNI));
        }
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            // Se i campi base sono invalidi, non ha senso cercare conflitti
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $this->validaChiusure($validator);
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $this->validaConflitti($validator);
        });
    }

    /**
     * Niente prenotazioni nei giorni in cui la sede dello spazio è chiusa
     * (#36): festività nazionali e calendario chiusure (#34). L'errore dà il
     * motivo e la prima data con la stessa fascia aperta e libera. In
     * modifica il controllo vale solo se l'intervallo cambia.
     */
    protected function validaChiusure(Validator $validator): void
    {
        $dal = $this->date('dal');
        $al = $this->date('al');
        $spazio = Spazio::query()->find((string) $this->input('spazio_id'));

        if ($dal === null || $al === null || $spazio === null) {
            return;
        }

        $prenotazione = $this->route('prenotazione');
        $ignoraId = $prenotazione instanceof PrenotazioneSpazio ? $prenotazione->id : null;
        if ($prenotazione instanceof PrenotazioneSpazio
            && $prenotazione->dal->equalTo($dal)
            && $prenotazione->al->equalTo($al)
            && $prenotazione->spazio_id === $spazio->id) {
            return;
        }

        $disponibilita = app(DisponibilitaSpazio::class);
        // Fine esclusa: una prenotazione che finisce a mezzanotte non tocca il giorno dopo
        $ultimo = $al->copy()->subSecond();
        $chiusi = $disponibilita->giorniChiusi($spazio, $dal, $ultimo->lt($dal) ? $dal : $ultimo);
        if ($chiusi === []) {
            return;
        }

        $giorno = array_key_first($chiusi);
        $prima = $disponibilita->primaDataDisponibile($spazio, $dal, $al, $ignoraId);

        $validator->errors()->add('dal', sprintf(
            'Il %s la sede è chiusa (%s). %s',
            Carbon::parse($giorno)->format('d/m/Y'),
            $chiusi[$giorno],
            $prima !== null
                ? 'La prima data aperta e libera con lo stesso orario è '.$prima->translatedFormat('l j F Y').' alle '.$prima->format('H:i').'.'
                : 'Nel prossimo anno non c\'è una data aperta e libera con lo stesso orario.',
        ));
    }

    /**
     * Overlap sullo stesso spazio: blocca e indica la prenotazione esistente
     * (in modifica la prenotazione corrente è esclusa dal confronto).
     */
    protected function validaConflitti(Validator $validator): void
    {
        $prenotazione = $this->route('prenotazione');
        $ignoraId = $prenotazione instanceof PrenotazioneSpazio ? $prenotazione->id : null;

        // Normalizzati a Carbon: l'input datetime-local usa "T" mentre il DB
        // memorizza con lo spazio → il confronto deve avvenire su date reali.
        $dal = $this->date('dal');
        $al = $this->date('al');

        if ($dal === null || $al === null) {
            return;
        }

        $conflitto = PrenotazioneSpazio::query()
            ->inConflittoCon(
                (string) $this->input('spazio_id'),
                $dal,
                $al,
                $ignoraId
            )
            ->orderBy('dal')
            ->first();

        if ($conflitto !== null) {
            $validator->errors()->add(
                'dal',
                sprintf(
                    'Lo spazio è già prenotato per "%s" dal %s al %s. Scegli un altro orario.',
                    $conflitto->titolo,
                    $conflitto->dal->format('d/m/Y H:i'),
                    $conflitto->al->format('d/m/Y H:i'),
                )
            );
        }
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'spazio_id' => 'spazio',
            'titolo' => 'titolo/uso',
            'dal' => 'inizio',
            'al' => 'fine',
            'note' => 'note',
        ];
    }
}
