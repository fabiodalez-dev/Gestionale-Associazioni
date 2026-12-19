<?php

namespace App\Services\Iscrizioni;

use App\Models\Account;
use App\Models\DocumentoSocio;
use App\Models\Quota;
use App\Models\RichiestaIscrizione;
use App\Models\Socio;
use App\Models\StoricoAttivitaSocio;
use App\Models\Tessera;
use App\Models\Utente;
use App\Notifications\Iscrizioni\IscrizioneApprovataNotification;
use App\Notifications\Iscrizioni\IscrizioneRifiutataNotification;
use App\Services\Pagamenti\PaymentService;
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
 * - rifiuta(): motivo obbligatorio, il socio preiscritto creato dal form
 *   viene ELIMINATO (forceDelete: valori campi personalizzati e storico
 *   seguono via FK cascade), richiesta → rifiutata; richiesta_socio_at
 *   dell'account azzerato così può ripresentare la domanda.
 *
 * Allegati (issue #104): all'approvazione il certificato medico diventa un
 * documento del socio (tipo e scadenza dal modulo: approvare vale come
 * controllo della segreteria), la firma resta con la richiesta; al rifiuto
 * firma e certificato vengono cancellati insieme al socio preiscritto.
 * registraCertificato() fa lo stesso passaggio per le richieste approvate
 * in automatico (modalità diretta).
 *
 * Tutto in transazione con lockForUpdate sulla riga della richiesta
 * (doppio click / due admin concorrenti → il secondo riceve
 * IscrizioneException::richiestaGiaGestita). Le notifiche all'account
 * partono SEMPRE dopo il commit, best-effort.
 */
class ApprovazioneIscrizioneService
{
    public function __construct(
        private readonly PaymentService $pagamenti,
        private readonly AllegatiIscrizione $allegati = new AllegatiIscrizione,
    ) {}

    /**
     * Approva la richiesta. Ritorna la richiesta aggiornata; la tessera
     * eventualmente generata è esposta in ->tesseraGenerata (null se non
     * richiesta o già esistente per l'anno).
     *
     * La delibera di ammissione (f.14 del piano vita sociale) è opzionale:
     * se indicata viene salvata sulla richiesta (e quindi mostrata nel
     * libro soci) e riportata nello storico attività del socio.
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
    ): RichiestaIscrizione {
        /** @var Tessera|null $tessera */
        $tessera = null;
        /** @var Quota|null $quota */
        $quota = null;
        /** @var string|null $emailRichiedente */
        $emailRichiedente = null;

        $risultato = DB::transaction(function () use ($richiesta, $utente, $generaTessera, $generaQuota, $deliberaNumero, $deliberaData, &$tessera, &$quota, &$emailRichiedente): RichiestaIscrizione {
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
            ])->save();

            StoricoAttivitaSocio::create([
                'associazione_id' => $richiesta->associazione_id,
                'socio_id' => $socio->id,
                'tipo_attivita' => 'Approvazione iscrizione',
                'descrizione' => 'Richiesta di iscrizione dal sito approvata da '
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
                $tessera = $this->pagamenti->createTesseraForSocio($socio);
            }

            // Coerenza del tesseramento (vedi /quote, campagna rinnovi):
            // all'ammissione nasce la quota associativa dell'anno, da pagare.
            // Skippata se l'importo non è configurato o se la quota esiste già.
            if ($generaQuota) {
                $quota = $this->creaQuotaAmmissione($socio);
            }

            // Certificato medico del modulo → documento del socio. File
            // sparito o copia non riuscita: IscrizioneException e rollback,
            // la richiesta resta in attesa con il suo certificato
            $this->allegati->registraCertificato($richiesta, $socio, $utente);

            $richiesta->forceFill([
                'stato' => RichiestaIscrizione::STATO_APPROVATA,
                'gestita_da' => $utente->id,
                'gestita_at' => now(),
                // Delibera di ammissione opzionale (f.14): mostrata nel libro soci
                'delibera_numero' => filled($deliberaNumero) ? $deliberaNumero : null,
                'delibera_data' => filled($deliberaData) ? $deliberaData : null,
            ])->save();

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
     * Quota associativa dell'anno di tesseramento in corso all'ammissione:
     * importo dal tipo socio (se assegnato e con costo) altrimenti
     * dall'associazione.
     * Null se l'importo non è configurato o se una quota dell'anno esiste già.
     */
    protected function creaQuotaAmmissione(Socio $socio): ?Quota
    {
        $importo = $this->importoQuota($socio);

        if ($importo === null || $importo <= 0) {
            return null;
        }

        // Anno di tesseramento in corso (con la stagione sportiva, l'anno di
        // inizio stagione): lo stesso nella deduplica e nella quota creata
        $anno = $socio->associazione()->first()?->tesseramento()->annoTesseramento() ?? (int) now()->year;

        $esiste = Quota::allTenants()
            ->where('socio_id', $socio->id)
            ->where('anno', $anno)
            ->where('associativa', true)
            ->exists();

        if ($esiste) {
            return null;
        }

        return PaymentService::createQuotaForSocio($socio, $importo, anno: $anno);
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
     * Rifiuta la richiesta con motivo obbligatorio ed elimina il socio
     * preiscritto creato dal form (l'account resta e può riprovare).
     *
     * @throws IscrizioneException
     */
    public function rifiuta(RichiestaIscrizione $richiesta, Utente $utente, string $motivo): RichiestaIscrizione
    {
        /** @var string|null $emailRichiedente */
        $emailRichiedente = null;

        $risultato = DB::transaction(function () use ($richiesta, $utente, $motivo, &$emailRichiedente): RichiestaIscrizione {
            $richiesta = $this->lockRichiesta($richiesta);

            if (! $richiesta->isInAttesa()) {
                throw IscrizioneException::richiestaGiaGestita();
            }

            $socioId = $richiesta->socio_id;

            // Email del preiscritto letta prima dell'eliminazione: serve per
            // comunicare l'esito a chi si è iscritto da ospite (senza account)
            $emailRichiedente = $this->emailSocio($socioId);

            // La richiesta va aggiornata PRIMA del forceDelete del socio
            // (la FK nullOnDelete azzererebbe socio_id solo sulla riga DB)
            $richiesta->forceFill([
                'stato' => RichiestaIscrizione::STATO_RIFIUTATA,
                'motivo_rifiuto' => $motivo,
                'socio_id' => null,
                'gestita_da' => $utente->id,
                'gestita_at' => now(),
            ])->save();

            // Firma e certificato vanno via con il socio preiscritto
            // (i file dopo il commit)
            $this->allegati->elimina($richiesta);

            // Elimina il socio preiscritto creato dal form (definitivo:
            // niente cestino; valori campi personalizzati e storico
            // attività seguono via FK cascade)
            if ($socioId !== null) {
                Socio::allTenants()->withTrashed()->find($socioId)?->forceDelete();
            }

            // L'account può presentare una nuova richiesta (e sparisce dal
            // contatore "richieste socio pendenti" della lista account)
            $this->account($richiesta)?->forceFill(['richiesta_socio_at' => null])->save();

            return $richiesta;
        });

        $this->notificaRichiedente($risultato, new IscrizioneRifiutataNotification($risultato), $emailRichiedente);

        return $risultato;
    }

    /**
     * Modalità diretta: la richiesta nasce approvata senza la segreteria e il
     * certificato resta con la richiesta. Qui la segreteria, dopo averlo
     * guardato, lo registra tra i documenti del socio.
     *
     * @throws IscrizioneException
     */
    public function registraCertificato(RichiestaIscrizione $richiesta, Utente $utente): DocumentoSocio
    {
        return DB::transaction(function () use ($richiesta, $utente): DocumentoSocio {
            $richiesta = $this->lockRichiesta($richiesta);

            if (! $richiesta->isApprovata() || ! $richiesta->haCertificatoDaRegistrare()) {
                throw IscrizioneException::certificatoNonRegistrabile();
            }

            $socio = $this->socioPreiscritto($richiesta);

            return $this->allegati->registraCertificato($richiesta, $socio, $utente)
                ?? throw IscrizioneException::certificatoNonRegistrabile();
        });
    }

    // ------------------------------------------------------------------
    // Helper interni
    // ------------------------------------------------------------------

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
