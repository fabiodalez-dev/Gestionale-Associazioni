<?php

namespace App\Http\Requests\Asd;

use App\Models\Corso;
use App\Rules\SedeNelPerimetro;
use App\Settings\AsdFiscoSettings;
use App\Support\ModalitaAsdAttiva;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Corso o centro estivo (issue #83). Autorizzazione nel
 * controller (CorsoPolicy).
 */
class CorsoRequest extends FormRequest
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
            'nome' => ['required', 'string', 'max:150'],
            'descrizione' => ['nullable', 'string', 'max:5000'],
            'tipo' => ['required', Rule::in(array_keys(Corso::TIPI))],
            'disciplina' => ['nullable', 'string', 'max:100'],
            // Nel perimetro di sede dell'utente: chi è limitato sceglie una
            // delle sue sedi, non "tutta l'associazione"
            'sede_id' => SedeNelPerimetro::regole(Corso::currentAssociazioneId()),
            'stagione' => ['nullable', 'integer', 'between:2000,2100'],
            'data_inizio' => ['nullable', 'date'],
            'data_fine' => ['nullable', 'date', 'after_or_equal:data_inizio'],
            'capienza' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'eta_min' => ['nullable', 'integer', 'min:0', 'max:120'],
            // Il confronto solo con un minimo indicato: "fino a 12 anni" basta
            'eta_max' => ['nullable', 'integer', 'min:0', 'max:120', Rule::when($this->filled('eta_min'), ['gte:eta_min'])],
            // Il certificato medico esiste solo con la modalità ASD/SSD: spenta, resta quello salvato
            'certificato_richiesto' => [Rule::requiredIf(ModalitaAsdAttiva::per(Corso::currentAssociazioneId())), 'exclude_without:certificato_richiesto', Rule::in(array_keys(Corso::CERTIFICATI))],
            'stato' => ['required', Rule::in(array_keys(Corso::STATI))],
            // Natura fiscale (fase 6): assente nei form precedenti, resta quella salvata
            'natura' => ['sometimes', Rule::in(array_keys(AsdFiscoSettings::NATURE))],
            // Sito e iscrizioni online: assenti nei form precedenti, restano quelli salvati
            'sul_sito' => ['sometimes', 'boolean'],
            'iscrizioni_online' => ['sometimes', 'boolean'],
            'iscrizioni_approvazione' => ['sometimes', 'boolean'],
            'iscrizioni_dal' => ['nullable', 'date_format:Y-m-d'],
            'iscrizioni_al' => ['nullable', 'date_format:Y-m-d', Rule::when($this->filled('iscrizioni_dal'), ['after_or_equal:iscrizioni_dal'])],
            'iscrizioni_giorni_pagamento' => ['nullable', 'integer', 'between:1,60'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'nome' => 'nome',
            'descrizione' => 'descrizione',
            'tipo' => 'tipo',
            'disciplina' => 'disciplina',
            'sede_id' => 'sede',
            'stagione' => 'stagione',
            'data_inizio' => 'data di inizio',
            'data_fine' => 'data di fine',
            'capienza' => 'capienza',
            'eta_min' => 'età minima',
            'eta_max' => 'età massima',
            'certificato_richiesto' => 'certificato richiesto',
            'stato' => 'stato',
            'natura' => 'natura fiscale',
            'iscrizioni_dal' => 'apertura delle iscrizioni',
            'iscrizioni_al' => 'chiusura delle iscrizioni',
            'iscrizioni_giorni_pagamento' => 'giorni per pagare',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'eta_max.gte' => 'L\'età massima non può essere minore di quella minima.',
        ];
    }
}
