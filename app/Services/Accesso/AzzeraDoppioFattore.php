<?php

namespace App\Services\Accesso;

use App\Models\CalendarioFeedToken;
use App\Models\Utente;
use App\Notifications\Auth\DoppioFattoreAzzeratoNotification;
use Illuminate\Support\Facades\DB;

/**
 * Toglie la verifica in due passaggi a chi ha perso il telefono e i codici di
 * recupero (#515), dal pannello o da riga di comando. Chi la aveva tolta di
 * mezzo per rubare l'account non deve trovare niente di aperto: cadono anche le
 * sessioni, i token API e il calendario personale, e la persona riceve un'email.
 *
 * L'obbligo dell'associazione conserva la sua data: se il tempo per attivarla
 * era finito, al prossimo accesso si può solo riattivarla.
 */
class AzzeraDoppioFattore
{
    public function __construct(private readonly SessioniStaff $sessioni) {}

    /** Anche un'attivazione lasciata a metà si può azzerare. */
    public function serve(Utente $utente): bool
    {
        return $utente->two_factor_secret !== null || $utente->two_factor_confirmed_at !== null;
    }

    /** @param  Utente|null  $chi  null da riga di comando */
    public function esegui(Utente $utente, ?Utente $chi): void
    {
        DB::transaction(function () use ($utente, $chi): void {
            $utente->forceFill([
                'two_factor_secret' => null,
                'two_factor_recovery_codes' => null,
                'two_factor_confirmed_at' => null,
            ])->save();
            $utente->revocaSessioni();
            $this->sessioni->chiudiDopoRevoca(request(), $utente);
            // L'indirizzo segreto può essere sul telefono perso
            CalendarioFeedToken::revocaTutti($utente);

            activity('sicurezza')->causedByAnonymous()->causedBy($chi)->performedOn($utente)
                ->log('Azzerato il doppio fattore'.($chi === null ? ' da riga di comando' : ''));
        });

        // Senza un server di posta il doppio fattore è comunque azzerato
        rescue(fn () => $utente->notify(new DoppioFattoreAzzeratoNotification($chi?->nome_completo)));
    }
}
