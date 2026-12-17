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

        return [
            'nome' => ['required', 'string', 'max:150'],
            'tipo' => ['required', Rule::in(array_keys(PianoAbbonamento::TIPI))],
            // Il corso già collegato al piano resta valido anche se nel
            // frattempo è stato eliminato: modificare il prezzo non lo stacca
            'corso_id' => ['nullable', 'uuid', Rule::exists('corsi', 'id')->where('associazione_id', session('associazione_id'))
                ->where(fn ($q) => $q->whereNull('deleted_at')->orWhere('id', $this->pianoCorrente()?->corso_id))],
            'durata_mesi' => $carnet ? ['prohibited'] : ['nullable', 'integer', 'min:1', 'max:24', 'prohibits:validita_giorni'],
            'ingressi' => $carnet ? ['required', 'integer', 'min:1', 'max:1000'] : ['prohibited'],
            'validita_giorni' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'prezzo' => ['required', 'numeric', 'min:0', 'max:99999.99'],
            // Rate (fase 7): solo per i piani a periodo; vuoto o 1 = rata unica
            'rate' => $carnet ? ['nullable', 'integer', 'max:1'] : ['nullable', 'integer', 'min:1', 'max:12'],
            'rate_ogni_mesi' => ['nullable', 'integer', 'min:1', 'max:12'],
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
        $dati['natura'] = filled($dati['natura'] ?? null) ? $dati['natura'] : null;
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
            'natura' => 'natura fiscale',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'durata_mesi.prohibited' => 'Un carnet non ha una durata in mesi: indica i giorni di validità.',
            'durata_mesi.prohibits' => 'Indica la durata in mesi oppure in giorni, non entrambe.',
            'ingressi.prohibited' => 'Gli ingressi valgono solo per i carnet.',
            'rate.max' => 'Un carnet si paga in una sola rata; un piano a periodo al massimo in 12.',
        ];
    }
}
