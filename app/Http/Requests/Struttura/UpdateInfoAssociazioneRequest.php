<?php

namespace App\Http\Requests\Struttura;

use App\Settings\EnteSettings;
use Illuminate\Validation\Rule;

/**
 * Dati anagrafici del tenant (spec §4.2.3). Qui NON si toccano
 * attiva e costo_tessera (riservati al super_admin in Gestione Associazioni).
 * Il tipo di ente va in EnteSettings: assente o vuoto, resta quello salvato.
 */
class UpdateInfoAssociazioneRequest extends ConfigurazioniRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $id = $this->associazioneCorrente()?->id;

        // email NOT NULL + unique, partita IVA e codice fiscale unique
        // (vincoli della tabella associazioni, come UpdateAssociazioneRequest)
        return [
            'nome' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('associazioni', 'email')->ignore($id)],
            'partita_iva' => ['nullable', 'string', 'max:20', Rule::unique('associazioni', 'partita_iva')->ignore($id)],
            'codice_fiscale' => ['nullable', 'string', 'max:16', Rule::unique('associazioni', 'codice_fiscale')->ignore($id)],
            'telefono' => ['nullable', 'string', 'max:20'],
            'indirizzo' => ['nullable', 'string', 'max:500'],
            'citta' => ['nullable', 'string', 'max:100'],
            'provincia' => ['nullable', 'string', 'size:2', 'alpha'],
            'cap' => ['nullable', 'digits:5'],
            // La stessa impostazione delle Soglie di legge, con lo stesso vincolo sul regime fiscale
            'tipo_ente' => ['nullable', Rule::in(array_keys(EnteSettings::TIPI)), function (string $campo, mixed $valore, \Closure $errore): void {
                if (! in_array($valore, ['odv', 'aps'], true) && $this->associazioneCorrente()?->impostazioni(EnteSettings::class)->regime_fiscale === 'forfettario') {
                    $errore('Il regime forfettario dell\'art. 86 è solo per ODV e APS: cambia prima il regime in Soglie di legge.');
                }
            }],
        ];
    }
}
