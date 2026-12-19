<?php

namespace App\Http\Requests\Struttura;

/**
 * Impostazioni delle ricevute (#113): dicitura per la detrazione delle spese
 * sportive dei ragazzi da 5 a 18 anni. Testo e attività vuoti tornano ai
 * valori predefiniti.
 */
class UpdateRicevuteRequest extends ConfigurazioniRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'detrazione_sport' => ['nullable', 'boolean'],
            'detrazione_sport_testo' => ['nullable', 'string', 'max:2000'],
            'detrazione_sport_attivita' => ['nullable', 'string', 'max:150'],
        ];
    }

    public function attributes(): array
    {
        return [
            'detrazione_sport_testo' => 'testo della dicitura',
            'detrazione_sport_attivita' => 'attività sportiva',
        ];
    }

    /** @return array{detrazione_sport: bool, detrazione_sport_testo: string, detrazione_sport_attivita: string} */
    public function impostazioni(): array
    {
        return [
            'detrazione_sport' => $this->boolean('detrazione_sport'),
            'detrazione_sport_testo' => (string) $this->validated('detrazione_sport_testo'),
            'detrazione_sport_attivita' => (string) $this->validated('detrazione_sport_attivita'),
        ];
    }
}
