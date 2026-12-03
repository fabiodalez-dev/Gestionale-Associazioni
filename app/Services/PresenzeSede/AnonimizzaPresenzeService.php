<?php

namespace App\Services\PresenzeSede;

use App\Models\PresenzaSede;
use App\Models\Socio;
use Illuminate\Database\Eloquent\Builder;

/**
 * Anonimizzazione del registro presenze in sede (issue #52).
 *
 * Le presenze servono per le statistiche, non per sapere chi era in sede un
 * anno fa: dopo GIORNI_CONSERVAZIONE giorni (o subito, quando il socio viene
 * eliminato o cessa) la riga perde socio, nome e motivo dell'ospite. Restano
 * sede, data e ora, metodo (tessera / nome / ospite): totali, giorni, fasce
 * orarie e ripartizione soci/ospiti non cambiano.
 *
 * Gli UPDATE sono in blocco e senza global scope, su tutti i tenant (come
 * cestino:svuota), e idempotenti: le righe già anonimizzate non si toccano.
 */
class AnonimizzaPresenzeService
{
    public const GIORNI_CONSERVAZIONE = 365;

    /**
     * Presenze più vecchie del periodo di conservazione, su tutti i tenant.
     *
     * @return int righe anonimizzate
     */
    public function anonimizzaScadute(): int
    {
        return $this->anonimizza(
            $this->daAnonimizzare()->where('entrata_at', '<', now()->subDays(self::GIORNI_CONSERVAZIONE))
        );
    }

    /**
     * Tutte le presenze del socio, a prescindere dall'età (eliminazione o cessazione).
     *
     * @return int righe anonimizzate
     */
    public function anonimizzaSocio(Socio $socio): int
    {
        return $this->anonimizza(
            $this->daAnonimizzare()
                ->where('associazione_id', $socio->associazione_id)
                ->where('socio_id', $socio->id)
        );
    }

    /**
     * @return Builder<PresenzaSede>
     */
    private function daAnonimizzare(): Builder
    {
        return PresenzaSede::withoutGlobalScopes()->whereNull('anonimizzata_at');
    }

    /**
     * @param  Builder<PresenzaSede>  $query
     */
    private function anonimizza(Builder $query): int
    {
        return $query->toBase()->update([
            'socio_id' => null,
            'nome_ospite' => null,
            'motivo' => null,
            'anonimizzata_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
