<?php

namespace App\Http\Requests\Struttura;

use App\Models\Quota;
use App\Settings\AsdFiscoSettings;
use Illuminate\Validation\Rule;

/**
 * Impostazioni fiscali della modalità ASD/SSD (issue #83, fase 6) e natura
 * delle categorie di prima nota. Testi liberi: il contenuto lo decide
 * l'associazione con il consulente.
 */
class AsdFiscoRequest extends ConfigurazioniRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $massimo = 'max:'.AsdFiscoSettings::LUNGHEZZA_MASSIMA_TESTO;

        return [
            'detrazione_attiva' => ['nullable', 'boolean'],
            // Vuoto: il testo proposto (AsdFiscoSettings::TESTO_DETRAZIONE_PREDEFINITO)
            'detrazione_testo' => ['nullable', 'string', $massimo],
            'detrazione_attivita' => ['nullable', 'string', 'max:'.AsdFiscoSettings::LUNGHEZZA_MASSIMA_ATTIVITA],
            'detrazione_eta_min' => ['required', 'integer', 'min:0', 'max:120'],
            'detrazione_eta_max' => ['required', 'integer', 'min:0', 'max:120', 'gte:detrazione_eta_min'],
            'detrazione_categorie' => ['nullable', 'array'],
            'detrazione_categorie.*' => [Rule::in(array_keys(Quota::CATEGORIE))],
            'detrazione_metodi_esclusi' => ['nullable', 'array'],
            'detrazione_metodi_esclusi.*' => [Rule::in(array_keys(AsdFiscoSettings::METODI))],
            'ricevuta_piede' => ['nullable', 'string', $massimo],
            'iva_attiva' => ['nullable', 'boolean'],
            // Al massimo due decimali: il valore salvato è quello confermato
            'aliquota_iva_default' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'lt:100'],
            'nota_commerciale' => ['nullable', 'string', $massimo],
            // Natura delle categorie di prima nota del tenant: id => natura
            'categorie_natura' => ['nullable', 'array'],
            'categorie_natura.*' => [Rule::in(array_keys(AsdFiscoSettings::NATURE))],
        ];
    }

    /**
     * L'IVA si attiva solo con la partita IVA nell'anagrafica dell'associazione.
     */
    public function after(): array
    {
        return [
            function ($validator): void {
                if ($this->boolean('iva_attiva') && blank($this->associazioneCorrente()?->partita_iva)) {
                    $validator->errors()->add('iva_attiva', "Per lo scorporo dell'IVA serve la partita IVA nei dati dell'associazione.");
                }
            },
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'detrazione_testo' => 'testo della nota per la detrazione',
            'detrazione_attivita' => 'attività sportiva',
            'detrazione_eta_min' => 'età minima',
            'detrazione_eta_max' => 'età massima',
            'detrazione_categorie' => 'categorie di quota',
            'detrazione_metodi_esclusi' => 'metodi di pagamento esclusi',
            'ricevuta_piede' => 'piede della ricevuta',
            'iva_attiva' => 'scorporo IVA',
            'aliquota_iva_default' => 'aliquota IVA',
            'nota_commerciale' => 'nota per le attività commerciali',
            'categorie_natura.*' => 'natura della categoria',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'detrazione_eta_max.gte' => "L'età massima non può essere minore di quella minima.",
        ];
    }
}
