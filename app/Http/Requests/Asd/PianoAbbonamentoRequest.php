<?php

namespace App\Http\Requests\Asd;

use App\Models\PianoAbbonamento;
use App\Settings\AsdFiscoSettings;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Piano di abbonamento (modalità ASD/SSD, issue #83): a periodo (durata in
 * mesi o in giorni) o carnet (ingressi obbligatori, validità facoltativa).
 */
class PianoAbbonamentoRequest extends FormRequest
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
        $carnet = $this->input('tipo') === PianoAbbonamento::TIPO_CARNET;
        $aCadenza = ! $carnet && filled($this->input('fatturazione'));

        return [
            'nome' => ['required', 'string', 'max:150'],
            'tipo' => ['required', Rule::in(array_keys(PianoAbbonamento::TIPI))],
            // Il corso già collegato al piano resta valido anche se nel
            // frattempo è stato eliminato: modificare il prezzo non lo stacca
            'corso_id' => ['nullable', 'uuid', Rule::exists('corsi', 'id')->where('associazione_id', session('associazione_id'))
                ->where(fn ($q) => $q->whereNull('deleted_at')->orWhere('id', $this->pianoCorrente()?->corso_id))],
            'durata_mesi' => $carnet || $aCadenza ? ['prohibited'] : ['nullable', 'integer', 'min:1', 'max:24', 'prohibits:validita_giorni'],
            'ingressi' => $carnet ? ['required', 'integer', 'min:1', 'max:1000'] : ['prohibited'],
            'validita_giorni' => $aCadenza ? ['prohibited'] : ['nullable', 'integer', 'min:1', 'max:1000'],
            'prezzo' => ['required', 'numeric', 'min:0', 'max:99999.99'],
            // Rate (fase 7): solo per i piani a periodo; vuoto o 1 = rata unica
            'rate' => $carnet || $aCadenza ? ['nullable', 'integer', 'max:1'] : ['nullable', 'integer', 'min:1', 'max:12'],
            'rate_ogni_mesi' => ['nullable', 'integer', 'min:1', 'max:12'],
            // Fatturazione a cadenza: una quota al mese o a trimestre del corso
            'fatturazione' => $carnet ? ['nullable', 'prohibited'] : ['nullable', Rule::in(array_keys(PianoAbbonamento::FATTURAZIONI))],
            'attivo' => ['nullable', 'boolean'],
            // Natura fiscale (fase 6): vuota = quella del corso
            'natura' => ['nullable', Rule::in(array_keys(AsdFiscoSettings::NATURE))],
        ];
    }

    private function pianoCorrente(): ?PianoAbbonamento
    {
        $piano = $this->route('piano');

        return $piano instanceof PianoAbbonamento ? $piano : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function dati(): array
    {
        $dati = $this->validated();
        $dati['attivo'] = $this->boolean('attivo', true);
        $dati['corso_id'] = filled($dati['corso_id'] ?? null) ? $dati['corso_id'] : null;
        // Senza la modalità ASD il campo non c'è: resta la natura già salvata
        if (array_key_exists('natura', $dati)) {
            $dati['natura'] = filled($dati['natura']) ? $dati['natura'] : null;
        }
        $dati['fatturazione'] = filled($dati['fatturazione'] ?? null) ? $dati['fatturazione'] : null;
        foreach (['durata_mesi', 'ingressi', 'validita_giorni', 'rate', 'rate_ogni_mesi'] as $campo) {
            $dati[$campo] = filled($dati[$campo] ?? null) ? (int) $dati[$campo] : null;
        }
        // Rata unica: niente intervallo salvato
        if (($dati['rate'] ?? null) === null || $dati['rate'] <= 1) {
            $dati['rate'] = null;
            $dati['rate_ogni_mesi'] = null;
        }

        return $dati;
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'nome' => 'nome',
            'tipo' => 'tipo',
            'corso_id' => 'corso',
            'durata_mesi' => 'durata in mesi',
            'ingressi' => 'ingressi',
            'validita_giorni' => 'giorni di validità',
            'prezzo' => 'prezzo',
            'rate' => 'numero di rate',
            'rate_ogni_mesi' => 'mesi tra le rate',
            'fatturazione' => 'fatturazione',
            'natura' => 'natura fiscale',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'durata_mesi.prohibits' => 'Indica la durata in mesi oppure in giorni, non entrambe.',
            'ingressi.prohibited' => 'Gli ingressi valgono solo per i carnet.',
            'rate.max' => $this->input('tipo') !== PianoAbbonamento::TIPO_CARNET && filled($this->input('fatturazione'))
                ? 'Un piano con una quota al mese o a trimestre non si divide in rate.'
                : 'Un carnet si paga in una sola rata; un piano a periodo al massimo in 12.',
            'durata_mesi.prohibited' => filled($this->input('fatturazione')) && $this->input('tipo') !== PianoAbbonamento::TIPO_CARNET
                ? 'Un piano con una quota al mese o a trimestre dura quanto il corso: lascia vuota la durata.'
                : 'Un carnet non ha una durata in mesi: indica i giorni di validità.',
            'validita_giorni.prohibited' => 'Un piano con una quota al mese o a trimestre dura quanto il corso: lascia vuoti i giorni.',
            'fatturazione.prohibited' => 'Un carnet si paga all\'acquisto: la quota al mese o a trimestre vale per gli abbonamenti a periodo.',
        ];
    }
}
