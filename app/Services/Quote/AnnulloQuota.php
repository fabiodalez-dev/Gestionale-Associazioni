<?php

namespace App\Services\Quote;

use App\Models\Quota;
use App\Models\Utente;
use App\Services\Asd\QuoteAttivitaSportive;
use Illuminate\Support\Facades\DB;

/**
 * Annullo di una quota non pagata (#404): non è più dovuta ma resta in elenco,
 * e si può ripristinare. Una quota pagata non si annulla: prima va tolto
 * l'incasso. Ogni metodo restituisce il motivo del rifiuto, null se è andata.
 */
class AnnulloQuota
{
    public function annulla(Quota $quota, string $motivo, Utente $utente): ?string
    {
        return DB::transaction(function () use ($quota, $motivo, $utente): ?string {
            // Riletta sotto lock: un pagamento online può essere appena arrivato
            $quota = Quota::query()->whereKey($quota->getKey())->lockForUpdate()->first();
            if ($quota === null) {
                return 'La quota è già stata annullata o eliminata.';
            }
            if (! QuoteAttivitaSportive::nonPagata($quota)) {
                return 'La quota risulta pagata: non si può annullare.';
            }
            if (CalcoloQuota::addebitoInCorso($quota)) {
                return 'La quota ha un addebito SEPA in corso: aspetta l\'esito della banca.';
            }
            if (CalcoloQuota::checkoutInCorso($quota)) {
                return 'Un pagamento online è stato aperto nell\'ultimo giorno e può ancora arrivare: riprova domani.';
            }
            $quota->forceFill([
                'annullata_at' => now(),
                'annullata_da' => $utente->id,
                'motivo_annullamento' => $motivo,
                // Un link già spedito non vale più, nemmeno dopo un ripristino
                'payment_token' => null,
                'payment_token_expires' => null,
            ])->save();

            return null;
        });
    }

    public function ripristina(Quota $quota): ?string
    {
        return DB::transaction(function () use ($quota): ?string {
            $quota = Quota::query()->conAnnullate()->whereKey($quota->getKey())->lockForUpdate()->first();
            if ($quota === null || ! $quota->isAnnullata()) {
                return 'La quota non è annullata.';
            }
            $quota->forceFill(['annullata_at' => null, 'annullata_da' => null, 'motivo_annullamento' => null])->save();

            return null;
        });
    }
}
