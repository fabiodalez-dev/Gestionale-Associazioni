<?php

namespace App\Http\Requests\Struttura;

/**
 * Prolungamento delle tessere a fine stagione (modalità ASD/SSD, issue
 * #83): solo chi gestisce le configurazioni dell'associazione.
 */
class ProlungaTessereStagioneRequest extends ConfigurazioniRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [];
    }
}
