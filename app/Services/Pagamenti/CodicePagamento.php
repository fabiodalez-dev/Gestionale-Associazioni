<?php

namespace App\Services\Pagamenti;

use App\Models\PagamentoCumulativo;
use App\Models\Prenotazione;
use App\Models\Quota;

/**
 * Codice che chi paga scrive nella causale del bonifico: 8 caratteri senza
 * quelli che si confondono. Quote e pagamenti unici stanno in due tabelle, ma
 * l'abbinamento dell'estratto conto li cerca insieme: qui si sceglie un codice
 * che nell'associazione non ha nessuno, nemmeno una quota annullata, che si
 * può ripristinare, o di una sede che chi lavora non vede.
 */
class CodicePagamento
{
    private const LUNGHEZZA = 8;

    public function libero(string $associazioneId): string
    {
        do {
            $codice = $this->estrai();
        } while ($this->usato($associazioneId, $codice));

        return $codice;
    }

    /** Separato perché i test possano scegliere i codici estratti. */
    protected function estrai(): string
    {
        $alfabeto = Prenotazione::ALFABETO_CODICE;

        return implode('', array_map(fn (): string => $alfabeto[random_int(0, strlen($alfabeto) - 1)], range(1, self::LUNGHEZZA)));
    }

    private function usato(string $associazioneId, string $codice): bool
    {
        return Quota::query()->withoutGlobalScopes()->where('associazione_id', $associazioneId)->where('codice_pagamento', $codice)->exists()
            || PagamentoCumulativo::query()->withoutGlobalScopes()->where('associazione_id', $associazioneId)->where('codice', $codice)->exists();
    }
}
