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

    /** Le righe di rata lasciate vuote si ignorano; il prezzo di un piano a rate scelte è la loro somma. */
    protected function prepareForValidation(): void
    {
        $decimale = fn (mixed $v): mixed => is_string($v) ? str_replace(',', '.', trim($v)) : $v;
        $rate = collect(is_array($this->input('rate_scelte')) ? $this->input('rate_scelte') : [])
            ->filter(fn (mixed $r): bool => is_array($r) && (filled($r['importo'] ?? null) || filled($r['scadenza'] ?? null)))
            ->map(fn (array $r): array => ['importo' => $decimale($r['importo'] ?? null), 'scadenza' => $r['scadenza'] ?? null])
            ->values();

        $this->merge(['rate_scelte' => $rate->all()]);
        if ($rate->isNotEmpty() && $rate->every(fn (array $r): bool => is_numeric($r['importo']))) {
            $this->merge(['prezzo' => number_format((float) $rate->sum(fn (array $r): float => (float) $r['importo']), 2, '.', '')]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $carnet = $this->input('tipo') === PianoAbbonamento::TIPO_CARNET;
        $aCadenza = ! $carnet && filled($this->input('fatturazione'));
        $scelte = $this->input('rate_scelte') !== [];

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
            'rate' => $carnet || $aCadenza || $scelte ? ['nullable', 'integer', 'max:1'] : ['nullable', 'integer', 'min:1', 'max:12'],
            'rate_ogni_mesi' => ['nullable', 'integer', 'min:1', 'max:12'],
            // Rate con importo e data scelti a mano, in alternativa a quelle uguali
            'rate_scelte' => $scelte && ($carnet || $aCadenza) ? ['prohibited'] : ['array', 'max:'.PianoAbbonamento::RATE_MASSIME],
            'rate_scelte.*.importo' => ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:99999.99'],
            'rate_scelte.*.scadenza' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before:2100-01-01'],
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
        $dati['rate_scelte'] = collect($dati['rate_scelte'] ?? [])
            ->map(fn (array $r): array => ['importo' => number_format((float) $r['importo'], 2, '.', ''), 'scadenza' => $r['scadenza']])
            ->sortBy('scadenza')->values()->all() ?: null;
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
            'rate_scelte' => 'rate',
            'rate_scelte.*.importo' => 'importo della rata',
            'rate_scelte.*.scadenza' => 'scadenza della rata',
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
            'rate_scelte.prohibited' => 'Le rate con importo e data valgono solo per gli abbonamenti a periodo senza una quota al mese o a trimestre.',
            'rate_scelte.max' => 'Un piano ha al massimo '.PianoAbbonamento::RATE_MASSIME.' rate.',
            'rate.max' => $this->input('rate_scelte') !== [] ? 'Indica il numero di rate oppure le rate con importo e data, non entrambi.' : ($this->input('tipo') !== PianoAbbonamento::TIPO_CARNET && filled($this->input('fatturazione'))
                ? 'Un piano con una quota al mese o a trimestre non si divide in rate.'
                : 'Un carnet si paga in una sola rata; un piano a periodo al massimo in 12.'),
            'durata_mesi.prohibited' => filled($this->input('fatturazione')) && $this->input('tipo') !== PianoAbbonamento::TIPO_CARNET
                ? 'Un piano con una quota al mese o a trimestre dura quanto il corso: lascia vuota la durata.'
                : 'Un carnet non ha una durata in mesi: indica i giorni di validità.',
            'validita_giorni.prohibited' => 'Un piano con una quota al mese o a trimestre dura quanto il corso: lascia vuoti i giorni.',
            'fatturazione.prohibited' => 'Un carnet si paga all\'acquisto: la quota al mese o a trimestre vale per gli abbonamenti a periodo.',
        ];
    }
}
