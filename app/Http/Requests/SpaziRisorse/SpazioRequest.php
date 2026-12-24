<?php

namespace App\Http\Requests\SpaziRisorse;

use App\Models\Sede;
use App\Models\Spazio;
use App\Rules\SedeNelPerimetro;
use App\Settings\AsdFiscoSettings;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validazione creazione/modifica spazio (f.7 piano "Organizzazione 3").
 *
 * L'autorizzazione è delegata alla SpazioPolicy nel controller; sede_id è
 * vincolato a una sede DELLO STESSO tenant (la regola exists è scopata su
 * associazione_id, perché Rule::exists ignora il global scope Eloquent).
 */
class SpazioRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'attivo' => $this->has('attivo') ? $this->boolean('attivo') : true,
            'sede_id' => $this->filled('sede_id') ? $this->input('sede_id') : null,
            'capienza' => $this->filled('capienza') ? $this->input('capienza') : null,
        ]);
        // Regole per i soci: vuoto = nessun limite
        foreach (['soci_max_settimana', 'soci_ore_pagamento', 'soci_giorni', 'soci_natura'] as $campo) {
            if ($this->has('prenotabile_soci') && ! $this->filled($campo)) {
                $this->merge([$campo => null]);
            }
        }
        if (is_array($this->input('soci_giorni'))) {
            $this->merge(['soci_giorni' => array_values(array_map(intval(...), array_filter($this->input('soci_giorni'), is_scalar(...))))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'nome' => ['required', 'string', 'max:150'],
            'descrizione' => ['nullable', 'string', 'max:5000'],
            'capienza' => ['nullable', 'integer', 'min:1', 'max:4294967295'],
            // Solo sedi del tenant e, per gli utenti limitati, una delle loro
            'sede_id' => SedeNelPerimetro::regole(Spazio::currentAssociazioneId()),
            'attivo' => ['required', 'boolean'],
            'prenotabile_soci' => ['sometimes', 'boolean'],
            'soci_approvazione' => ['sometimes', 'boolean'],
            'soci_dalle' => ['nullable', 'required_if_accepted:prenotabile_soci', 'date_format:H:i'],
            'soci_alle' => ['nullable', 'required_if_accepted:prenotabile_soci', 'date_format:H:i', ...($this->input('soci_alle') === '00:00' ? [] : ['after:soci_dalle'])],
            'soci_giorni' => ['nullable', 'array'],
            'soci_giorni.*' => ['integer', 'between:1,7', 'distinct'],
            'soci_durata' => ['sometimes', 'required', 'integer', 'between:15,720'],
            'soci_anticipo_giorni' => ['sometimes', 'required', 'integer', 'between:1,365'],
            'soci_max_settimana' => ['nullable', 'integer', 'between:1,50'],
            'soci_tariffa' => ['sometimes', 'required', 'numeric', 'decimal:0,2', 'between:0,99999'],
            'soci_ore_annullo' => ['sometimes', 'required', 'integer', 'between:0,720'],
            'soci_ore_pagamento' => ['nullable', 'integer', 'between:1,720'],
            'soci_natura' => ['nullable', Rule::in(array_keys(AsdFiscoSettings::NATURE))],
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
            'capienza' => 'capienza',
            'sede_id' => 'sede',
            'attivo' => 'attivo',
            'soci_dalle' => 'orario di apertura',
            'soci_alle' => 'orario di chiusura',
            'soci_durata' => 'durata',
            'soci_anticipo_giorni' => 'anticipo massimo',
            'soci_max_settimana' => 'massimo a settimana',
            'soci_tariffa' => 'tariffa',
            'soci_ore_annullo' => 'termine per annullare',
            'soci_ore_pagamento' => 'ore per pagare',
            'soci_natura' => 'natura fiscale',
            'prenotabile_soci' => 'prenotabile dai soci',
        ];
    }
}
