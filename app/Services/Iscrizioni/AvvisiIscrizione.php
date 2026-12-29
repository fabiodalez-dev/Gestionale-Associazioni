<?php

namespace App\Services\Iscrizioni;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\IscrizioneDaConfermare;
use App\Models\RichiestaIscrizione;
use App\Models\Utente;
use App\Notifications\Iscrizioni\ConfermaEmailIscrizioneNotification;
use App\Notifications\Iscrizioni\ConfermaRichiestaInviataNotification;
use App\Notifications\Iscrizioni\RichiestaIscrizioneRicevutaNotification;
use App\Services\FrontendPubblico\LinguaSito;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/**
 * Email di una domanda di iscrizione, dal modulo del sito o dall'API. Partono
 * fuori dalla transazione: se l'invio fallisce la domanda resta valida.
 */
class AvvisiIscrizione
{
    /** Link per confermare l'indirizzo di chi non ha un account. */
    public function conferma(IscrizioneDaConfermare $pendente, Associazione $associazione, string $url): void
    {
        try {
            Notification::route('mail', $pendente->email)->notify((new ConfermaEmailIscrizioneNotification(
                $associazione,
                $url,
                Str::limit(trim((string) ($pendente->dati_form['nome'] ?? '')), 50, ''),
            ))->locale(LinguaSito::perEmail($associazione, $pendente->dati_form['lingua'] ?? null)));
        } catch (\Throwable $e) {
            Log::error('Iscrizione ospite: email di conferma non inviata', ['associazione_id' => $associazione->id, 'error' => $e->getMessage()]);
        }
    }

    /** Domanda registrata: avviso agli amministratori e riepilogo a chi l'ha fatta. */
    public function ricevuta(RichiestaIscrizione $richiesta, ?Account $account = null): void
    {
        $this->segreteria($richiesta);
        $this->richiedente($richiesta, $account);
    }

    private function segreteria(RichiestaIscrizione $richiesta): void
    {
        try {
            $admins = Utente::query()
                ->where('associazione_id', $richiesta->associazione_id)
                ->where('ruolo', Utente::RUOLO_ADMIN_ASSOCIAZIONE)
                ->where('attivo', true)
                ->get();

            if ($admins->isNotEmpty()) {
                Notification::send($admins, new RichiestaIscrizioneRicevutaNotification($richiesta));
            }
        } catch (\Throwable $e) {
            Log::error('Iscrizione: notifica admin fallita', ['richiesta_id' => $richiesta->id, 'error' => $e->getMessage()]);
        }
    }

    private function richiedente(RichiestaIscrizione $richiesta, ?Account $account): void
    {
        try {
            if ($account !== null) {
                $account->notify(new ConfermaRichiestaInviataNotification($richiesta));

                return;
            }

            $socio = $richiesta->socio()->withoutGlobalScope('associazione')->withTrashed()->first();
            if ($socio !== null && filled($socio->email)) {
                Notification::route('mail', $socio->email)->notify((new ConfermaRichiestaInviataNotification($richiesta))->locale($socio->preferredLocale()));
            }
        } catch (\Throwable $e) {
            Log::error('Iscrizione: conferma al richiedente fallita', ['richiesta_id' => $richiesta->id, 'error' => $e->getMessage()]);
        }
    }
}
