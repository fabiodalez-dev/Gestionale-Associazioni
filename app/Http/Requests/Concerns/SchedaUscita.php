<?php

namespace App\Http\Requests\Concerns;

use App\Models\Evento;

/** Riquadro facoltativo dell'uscita: difficoltà, equipaggiamento, accessibilità (#424). */
trait SchedaUscita
{
    /** Solo le voci scritte; tutte vuote = nessuna scheda. I numeri si scrivono anche con la virgola. */
    private function preparaSchedaUscita(): void
    {
        $scheda = $this->input('scheda_uscita');
        if (! is_array($scheda)) {
            return;
        }
        $scheda = array_filter(
            array_intersect_key($scheda, Evento::SCHEDA_USCITA),
            fn (mixed $voce): bool => filled($voce),
        );
        foreach (['distanza_km', 'dislivello_m', 'durata_ore'] as $numero) {
            if (is_string($scheda[$numero] ?? null)) {
                $scheda[$numero] = str_replace(',', '.', trim($scheda[$numero]));
            }
        }
        $this->merge(['scheda_uscita' => $scheda === [] ? null : $scheda]);
    }

    /** @return array<string, list<string>> */
    private function regoleSchedaUscita(): array
    {
        return [
            'scheda_uscita' => ['sometimes', 'nullable', 'array'],
            'scheda_uscita.difficolta' => ['nullable', 'string', 'max:60'],
            'scheda_uscita.distanza_km' => ['nullable', 'decimal:0,1', 'between:0,999'],
            'scheda_uscita.dislivello_m' => ['nullable', 'integer', 'between:0,9999'],
            'scheda_uscita.durata_ore' => ['nullable', 'decimal:0,1', 'between:0,999'],
            'scheda_uscita.equipaggiamento' => ['nullable', 'string', 'max:500'],
            'scheda_uscita.accessibilita_motoria' => ['nullable', 'string', 'max:500'],
            'scheda_uscita.accessibilita_sensoriale' => ['nullable', 'string', 'max:500'],
            'scheda_uscita.trasporto_pubblico' => ['nullable', 'string', 'max:500'],
        ];
    }

    /** @return array<string, string> */
    private function nomiSchedaUscita(): array
    {
        return array_combine(
            array_map(fn (string $campo): string => 'scheda_uscita.'.$campo, array_keys(Evento::SCHEDA_USCITA)),
            array_map(mb_strtolower(...), array_values(Evento::SCHEDA_USCITA)),
        );
    }
}
