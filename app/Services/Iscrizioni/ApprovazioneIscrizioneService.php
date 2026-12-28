<?php

namespace App\Services\Iscrizioni;

use App\Models\Account;
use App\Models\Quota;
use App\Models\RegolaConservazione;
use App\Models\RichiestaIscrizione;
use App\Models\Socio;
use App\Models\StoricoAttivitaSocio;
use App\Models\Tessera;
use App\Models\Utente;
use App\Notifications\Iscrizioni\IscrizioneApprovataNotification;
use App\Notifications\Iscrizioni\IscrizioneRifiutataNotification;
use App\Services\Pagamenti\PaymentService;
use App\Services\Quote\TermineQuota;
use App\Services\Tessere\AnnoSociale;
use Illuminate\Notifications\Notification as NotificationMessage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * Gestione admin delle richieste di iscrizione socio (PIANO-ISCRIZIONI
 * §Admin, pagina "Richieste iscrizione"):
 *
 * - approva(): socio preiscritto → 'Attivo', account collegato
 *   (account.socio_id), tessera opzionale via
 *   PaymentService::createTesseraForSocio, richiesta → approvata
 *   con gestita_da/gestita_at;
 * - rifiuta(): motivo obbligatorio, il socio preiscritto resta come «Non
 *   ammesso» se chi decide lo sceglie (#260), altrimenti viene ELIMINATO (forceDelete: valori campi personalizzati e storico
 *   seguono via FK cascade), richiesta → rifiutata; richiesta_socio_at
 *   dell'account azzerato così può ripresentare la domanda.
 *
 * Tutto in transazione con lockForUpdate sulla riga della richiesta
 * (doppio click / due admin concorrenti → il secondo riceve
 * IscrizioneException::richiestaGiaGestita). Le notifiche all'account
 * partono SEMPRE dopo il commit, best-effort.
 */
class ApprovazioneIscrizioneService
{
    /** Quanto restano le schede di chi non è stato ammesso, finché l'associazione non sceglie altro. */
    public const MESI_CONSERVAZIONE = 12;

    public function __construct(private readonly PaymentService $pagamenti) {}

    /**
     * Approva la richiesta. Ritorna la richiesta aggiornata; la tessera
     * eventualmente generata è esposta in ->tesseraGenerata (null se non
     * richiesta o già esistente per l'anno).
     *
     * La delibera di ammissione (f.14 del piano vita sociale) è opzionale:
     * se indicata viene salvata sulla richiesta (e quindi mostrata nel
     * libro soci) e riportata nello storico attività del socio.
     *
     * $anno è quello di quota e tessera, l'anno in corso se manca (#268).
     * $quotaScadenza serve se quell'anno è già finito.
     *
     * @throws IscrizioneException
     */
    public function approva(
        RichiestaIscrizione $richiesta,
        Utente $utente,
        bool $generaTessera = false,
        ?string $deliberaNumero = null,
        ?string $deliberaData = null,
        bool $generaQuota = true,
        ?int $anno = null,
        ?string $quotaScadenza = null,
    ): RichiestaIscrizione {
        /** @var Tessera|null $tessera */
        $tessera = null;
        /** @var Quota|null $quota */
        $quota = null;
        /** @var string|null $emailRichiedente */
        $emailRichiedente = null;

        $risultato = DB::transaction(function () use ($richiesta, $utente, $generaTessera, $generaQuota, $deliberaNumero, $deliberaData, $anno, $quotaScadenza, &$tessera, &$quota, &$emailRichiedente): RichiestaIscrizione {
            $richiesta = $this->lockRichiesta($richiesta);

            if (! $richiesta->isInAttesa()) {
                throw IscrizioneException::richiestaGiaGestita();
            }

            $socio = $this->socioPreiscritto($richiesta);
            $account = $this->account($richiesta);

            // Email per l'esito letta qui, come in rifiuta(): dopo il commit
            // un errore di lettura darebbe un 500 su un'approvazione già salvata
            $emailRichiedente = $this->emailSocio($socio->id);

            if ($account !== null && $account->socio_id !== null && $account->socio_id !== $socio->id) {
                throw IscrizioneException::accountGiaCollegato();
            }

            // Socio "In Attesa" → "Attivo". La data di iscrizione diventa la
            // data di ammissione (delibera, se indicata, altrimenti oggi), come
            // alla conferma in segreteria e all'attivazione via webhook: il
            // libro soci ordina e numera per data_iscrizione.
            $socio->forceFill([
                'stato' => Socio::STATO_ATTIVO,
                'data_iscrizione' => filled($deliberaData)
                    ? Carbon::parse($deliberaData)->toDateString()
                    : now()->toDateString(),
                // Quota e tessera direttamente per l'anno dopo: per quello in corso non è da rinnovare (#286)
                'ammesso_per_anno' => ($generaQuota || $generaTessera) && $anno > AnnoSociale::delSocio($socio)->inCorso() ? $anno : null,
            ])->save();

            StoricoAttivitaSocio::create([
                'associazione_id' => $richiesta->associazione_id,
                'socio_id' => $socio->id,
                'tipo_attivita' => 'Approvazione iscrizione',
                'descrizione' => ($richiesta->isCartacea() ? 'Domanda di iscrizione su carta approvata da ' : 'Richiesta di iscrizione dal sito approvata da ')
                    .trim(($utente->nome ?? '').' '.($utente->cognome ?? ''))
                    .(filled($deliberaNumero)
                        ? sprintf(' (delibera di ammissione n. %s%s)', $deliberaNumero, filled($deliberaData) ? ' del '.Carbon::parse($deliberaData)->format('d/m/Y') : '')
                        : '')
                    .'.',
                'dettagli_json' => filled($deliberaNumero) ? [
                    'delibera_numero' => $deliberaNumero,
                    'delibera_data' => $deliberaData,
                ] : null,
                'data_attivita' => now(),
            ]);

            // Collega l'account del frontend pubblico al socio
            $account?->forceFill(['socio_id' => $socio->id])->save();

            if ($generaTessera) {
                // Idempotente per (associazione, socio, anno): null se già emessa
                $tessera = $this->pagamenti->createTesseraForSocio($socio, $anno);
            }

            // Coerenza del tesseramento (vedi /quote, campagna rinnovi):
            // all'ammissione nasce la quota associativa dell'anno, da pagare.
            // Skippata se l'importo non è configurato o se la quota esiste già.
            if ($generaQuota) {
                $quota = $this->creaQuotaAmmissione($socio, $anno, $quotaScadenza, $deliberaData);
            }

            $richiesta->forceFill([
                'stato' => RichiestaIscrizione::STATO_APPROVATA,
                // Nel frattempo la scheda può essere stata corretta, per esempio con l'email
                'dati_form' => $richiesta->isCartacea() ? DomandeCartacee::dati($socio) : $richiesta->dati_form,
                'gestita_da' => $utente->id,
                'gestita_at' => now(),
                // Delibera di ammissione opzionale (f.14): mostrata nel libro soci
                'delibera_numero' => filled($deliberaNumero) ? $deliberaNumero : null,
                'delibera_data' => filled($deliberaData) ? $deliberaData : null,
            ])->save();
            activity()->causedBy($utente)->performedOn($richiesta)->event('domanda_approvata')->withProperties($richiesta->only(['delibera_numero', 'delibera_data']))->log('domanda_approvata');

            return $richiesta;
        });

        $this->notificaRichiedente($risultato, new IscrizioneApprovataNotification(
            $risultato,
            $tessera?->numero_tessera,
            $tessera?->id,
            $this->linkPagamentoQuota($quota)
        ), $emailRichiedente);

        return $risultato;
    }

    /**
     * Quota associativa dell'anno all'ammissione, quello in corso se non indicato: importo dal
     * tipo socio (se assegnato e con costo) altrimenti dall'associazione.
     * Null se l'importo non è configurato o se una quota dell'anno esiste già.
     */
    protected function creaQuotaAmmissione(Socio $socio, ?int $anno = null, ?string $scadenza = null, ?string $delibera = null): ?Quota
    {
        $anno ??= AnnoSociale::delSocio($socio)->corrente();
        $importo = $this->importoQuota($socio);

        if ($importo === null || $importo <= 0) {
            return null;
        }

        // Una quota di corso o carnet dell'anno (modalità ASD) non è la quota sociale
        $esiste = Quota::allTenants()
            ->associative()
            ->where('socio_id', $socio->id)
            ->where('anno', $anno)
            ->exists();

        if ($esiste) {
            return null;
        }

        $associazione = $socio->associazione()->first();
        $scadenza ??= $associazione === null ? null : app(TermineQuota::class)->ammissione($associazione, $socio->sede_id, $delibera);

        return PaymentService::createQuotaForSocio($socio, $importo, anno: $anno, scadenza: $scadenza);
    }

    protected function importoQuota(Socio $socio): ?float
    {
        $daTipo = $socio->tipo_socio_id !== null
            ? $socio->tipoSocio()->withoutGlobalScopes()->first()?->costo_tessera
            : null;

        $importo = $daTipo ?? $socio->associazione()->first()?->costo_tessera;

        return $importo !== null ? (float) $importo : null;
    }

    /**
     * Link pubblico di pagamento per la quota appena creata (best-effort:
     * un errore nella generazione del token non blocca l'approvazione).
     */
    protected function linkPagamentoQuota(?Quota $quota): ?string
    {
        if ($quota === null) {
            return null;
        }

        try {
            $token = $this->pagamenti->generatePaymentToken($quota);

            return route('pagamento.show', ['token' => $token]);
        } catch (\Throwable $e) {
            Log::warning('ApprovazioneIscrizioneService: link pagamento non generato', [
                'quota_id' => $quota->id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Rifiuta la richiesta con motivo obbligatorio. La scheda preiscritta si
     * elimina (l'account resta e può riprovare) oppure, se chi decide lo
     * sceglie, resta come «Non ammesso» fino al termine di conservazione.
     *
     * @throws IscrizioneException
     */
    public function rifiuta(RichiestaIscrizione $richiesta, Utente $utente, string $motivo, bool $conserva = false): RichiestaIscrizione
    {
        /** @var string|null $emailRichiedente */
        $emailRichiedente = null;

        $risultato = DB::transaction(function () use ($richiesta, $utente, $motivo, $conserva, &$emailRichiedente): RichiestaIscrizione {
            $richiesta = $this->lockRichiesta($richiesta);

            if (! $richiesta->isInAttesa()) {
                throw IscrizioneException::richiestaGiaGestita();
            }

            $socio = $richiesta->socio_id === null ? null : Socio::allTenants()->withTrashed()->lockForUpdate()->find($richiesta->socio_id);
            // Attivato a mano mentre la domanda era in attesa: eliminarlo toglierebbe un socio vero
            if ($socio !== null && ! in_array($socio->stato, [Socio::STATO_IN_ATTESA, Socio::STATO_IN_ATTESA_DI_PAGAMENTO], true)) {
                throw IscrizioneException::schedaNonInAttesa($socio->stato);
            }
            $elimina = ! $conserva && $richiesta->puoEliminareScheda($utente, $socio);
            $conserva = ! $elimina && $socio !== null && ! $socio->trashed();

            // Email del preiscritto letta prima dell'eliminazione: serve per
            // comunicare l'esito a chi si è iscritto da ospite (senza account)
            $emailRichiedente = $this->emailSocio($socio?->id);

            // La richiesta va aggiornata PRIMA del forceDelete del socio
            // (la FK nullOnDelete azzererebbe socio_id solo sulla riga DB)
            $richiesta->forceFill([
                'stato' => RichiestaIscrizione::STATO_RIFIUTATA,
                'motivo_rifiuto' => $motivo,
                'socio_id' => $conserva ? $socio->id : null,
                // Nel frattempo la scheda può essere stata corretta
                'dati_form' => $richiesta->isCartacea() && $socio !== null ? DomandeCartacee::dati($socio) : $richiesta->dati_form,
                'gestita_da' => $utente->id,
                'gestita_at' => now(),
                'ricorso_entro' => ($giorni = $richiesta->associazione?->iscrizioni()->ricorso_giorni ?? 0) > 0
                    ? now('Europe/Rome')->addDays($giorni)->toDateString()
                    : null,
            ])->save();
            // Il motivo si legge dalla domanda: nel registro resterebbe anche dopo averlo tolto da lì
            activity()->causedBy($utente)->performedOn($richiesta)->event('domanda_rifiutata')->log('domanda_rifiutata');

            if ($conserva) {
                $this->conserva($socio, $utente);
            } elseif ($elimina) {
                // Definitivo: niente cestino; valori campi personalizzati e
                // storico attività seguono via FK cascade
                $socio?->forceDelete();
            }

            // L'account può presentare una nuova richiesta (e sparisce dal
            // contatore "richieste socio pendenti" della lista account)
            $this->account($richiesta)?->forceFill(['richiesta_socio_at' => null])->save();

            return $richiesta;
        });

        $this->notificaRichiedente($risultato, new IscrizioneRifiutataNotification($risultato), $emailRichiedente);

        return $risultato;
    }

    // ------------------------------------------------------------------
    // Helper interni
    // ------------------------------------------------------------------

    /** La scheda resta, fuori dai soci. Con la prima nasce anche la regola che dice per quanto tempo. */
    private function conserva(Socio $socio, Utente $utente): void
    {
        $regola = ['associazione_id' => $socio->associazione_id, 'categoria' => 'schede_non_ammessi'];
        if (Socio::allTenants()->where('associazione_id', $socio->associazione_id)->where('stato', Socio::STATO_NON_AMMESSO)->doesntExist()
            && RegolaConservazione::allTenants()->where($regola)->doesntExist()) {
            RegolaConservazione::create($regola + ['mesi' => self::MESI_CONSERVAZIONE]);
        }
        $socio->forceFill(['stato' => Socio::STATO_NON_AMMESSO])->save();
        StoricoAttivitaSocio::create([
            'associazione_id' => $socio->associazione_id,
            'socio_id' => $socio->id,
            'tipo_attivita' => 'Domanda non approvata',
            'descrizione' => 'Domanda di iscrizione non approvata, registrata da '.$utente->nome_completo.'. Scheda conservata.',
            'data_attivita' => now(),
        ]);
    }

    /**
     * Rilettura della richiesta sotto lock (stato fresco, niente doppia
     * gestione concorrente).
     */
    protected function lockRichiesta(RichiestaIscrizione $richiesta): RichiestaIscrizione
    {
        return RichiestaIscrizione::query()
            ->withoutGlobalScope('associazione')
            ->whereKey($richiesta->id)
            ->lockForUpdate()
            ->firstOrFail();
    }

    /**
     * @throws IscrizioneException
     */
    protected function socioPreiscritto(RichiestaIscrizione $richiesta): Socio
    {
        $socio = $richiesta->socio_id !== null
            ? Socio::allTenants()->find($richiesta->socio_id)
            : null;

        if ($socio === null) {
            throw IscrizioneException::socioPreiscrittoMancante();
        }

        return $socio;
    }

    protected function account(RichiestaIscrizione $richiesta): ?Account
    {
        return $richiesta->account()
            ->withoutGlobalScope('associazione')
            ->first();
    }

    /**
     * Email del socio collegato alla richiesta (anche nel cestino), null se
     * assente.
     */
    protected function emailSocio(?string $socioId): ?string
    {
        if ($socioId === null) {
            return null;
        }

        $email = Socio::allTenants()->withTrashed()->whereKey($socioId)->value('email');

        return filled($email) ? (string) $email : null;
    }

    /**
     * Invio best-effort dell'esito al richiedente, SEMPRE dopo il commit:
     * un errore SMTP non fa mai rollback dell'approvazione/rifiuto.
     * Destinatario: l'account della richiesta; chi si è iscritto da ospite
     * (richiesta senza account) lo riceve all'email indicata nel modulo,
     * come la conferma di ricezione (IscrizioneController).
     */
    protected function notificaRichiedente(RichiestaIscrizione $richiesta, NotificationMessage $notifica, ?string $emailOspite): void
    {
        try {
            $account = $richiesta->account()
                ->withoutGlobalScope('associazione')
                ->first();

            if ($account === null) {
                if ($richiesta->account_id === null && filled($emailOspite)) {
                    Notification::route('mail', $emailOspite)->notify($notifica);
                }

                return;
            }

            if (! $account->attivo) {
                return;
            }

            $account->notify($notifica);
        } catch (\Throwable $e) {
            Log::error('ApprovazioneIscrizioneService: invio notifica fallito', [
                'richiesta_id' => $richiesta->id,
                'notifica' => $notifica::class,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
