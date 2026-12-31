<?php

namespace App\Services\Prenotazioni;

use App\Models\Account;
use App\Models\Prenotazione;
use App\Models\Socio;
use App\Models\Tutela;
use App\Services\Economia\SollecitoQuoteService;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;

/**
 * A chi si scrive per una prenotazione: l'account che l'ha fatta o, se l'ha
 * fatta la segreteria per chi non ne ha uno, l'indirizzo della scheda del
 * socio (del tutore, per un minorenne che non ha il suo).
 */
class DestinatarioPrenotazione
{
    /** Senza filtri di associazione o sede: gli avvisi partono anche dallo scheduler. */
    public static function di(Prenotazione $prenotazione): Account|AnonymousNotifiable|null
    {
        if ($prenotazione->account_id !== null) {
            $account = $prenotazione->account()->withoutGlobalScope('associazione')->first();

            return $account?->attivo === true ? $account : null;
        }
        $socio = self::socio($prenotazione);
        $indirizzo = $socio === null ? null : SollecitoQuoteService::indirizzo($socio);

        // L'indirizzo del tutore scritto nella scheda può essere di chi ha perso la tutela
        if ($socio === null || $indirizzo === null || ($socio->isMinorenne() && ! Tutela::indirizzoAffidabile($socio, $indirizzo))) {
            return null;
        }

        return Notification::route('mail', $indirizzo);
    }

    public static function socio(Prenotazione $prenotazione): ?Socio
    {
        return $prenotazione->socio_tutelato_id === null ? null
            : Socio::forAssociazione($prenotazione->associazione_id)->withoutGlobalScope('sede')->find($prenotazione->socio_tutelato_id);
    }

    /** Al momento dell'invio l'indirizzo è ancora quello giusto: dalla coda può passare del tempo. */
    public static function valeAncora(Prenotazione $prenotazione, AnonymousNotifiable $destinatario): bool
    {
        $oggi = self::di($prenotazione);

        return $oggi instanceof AnonymousNotifiable && $oggi->routes['mail'] === $destinatario->routes['mail'];
    }

    /** Riconosce l'indirizzo a cui è andato un link, senza scriverlo nel link. */
    public static function impronta(Prenotazione $prenotazione): ?string
    {
        $destinatario = self::di($prenotazione);

        return $destinatario === null ? null
            : hash_hmac('sha256', $prenotazione->id.'|'.mb_strtolower(trim(self::email($destinatario))), (string) config('app.key'));
    }

    public static function email(Account|AnonymousNotifiable $destinatario): string
    {
        return (string) ($destinatario instanceof Account ? $destinatario->email : $destinatario->routes['mail']);
    }
}
