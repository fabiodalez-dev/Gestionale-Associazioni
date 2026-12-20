<?php

namespace App\Http\Requests\Struttura;

class UpdateCertificatiMediciRequest extends ConfigurazioniRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // Giorni separati da virgola, es. "30, 7, 0"
            'promemoria' => ['required', 'string', 'max:100', 'regex:/^\s*\d{1,3}(\s*,\s*\d{1,3})*\s*$/', function (string $attributo, mixed $valore, \Closure $errore): void {
                // Al massimo 10 promemoria: la lista mostrata nel campo
                // ("365, 364, …") resta così sotto i 100 caratteri
                if (count(array_unique(array_map('intval', explode(',', (string) $valore)))) > 10) {
                    $errore('Al massimo 10 promemoria.');

                    return;
                }
                foreach (explode(',', (string) $valore) as $giorni) {
                    if ((int) $giorni > 365) {
                        $errore('Ogni promemoria va da 0 a 365 giorni prima della scadenza.');

                        return;
                    }
                }
            }],
            'obbligatorio_checkin' => ['nullable', 'boolean'],
            'esenzione_sotto_6_anni' => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'promemoria.regex' => 'Indica i giorni come numeri separati da virgola, es. 30, 7, 0.',
        ];
    }

    /** @return list<int> */
    public function stepPromemoria(): array
    {
        return array_map('intval', explode(',', (string) $this->validated('promemoria')));
    }
}
