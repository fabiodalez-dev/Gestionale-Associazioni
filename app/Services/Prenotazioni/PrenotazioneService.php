<?php

namespace App\Services\Prenotazioni;

use App\Models\Account;
use App\Models\Evento;
use App\Models\EventoPartecipante;
use App\Models\PagamentoDaVerificare;
use App\Models\PagamentoPrenotazione;
use App\Models\Prenotazione;
use App\Models\RimborsoPrenotazione;
use App\Models\Socio;
use App\Models\Tutela;
use App\Models\Utente;
use App\Notifications\Prenotazioni\AccontoPagatoNotification;
use App\Notifications\Prenotazioni\AnnullataNotification;
use App\Notifications\Prenotazioni\ConfermataNotification;
use App\Notifications\Prenotazioni\DaApprovareNotification;
use App\Notifications\Prenotazioni\EventoEsauritoNotification;
use App\Notifications\Prenotazioni\EventoRinviatoNotification;
use App\Notifications\Prenotazioni\InApprovazioneNotification;
use App\Notifications\Prenotazioni\InAttesaPagamentoNotification;
use App\Notifications\Prenotazioni\InListaAttesaNotification;
use App\Notifications\Prenotazioni\PagamentoInRitardoNotification;
use App\Notifications\Prenotazioni\PagamentoScadutoNotification;
use App\Notifications\Prenotazioni\PromemoriaEventoNotification;
use App\Notifications\Prenotazioni\PromozioneListaAttesaNotification;
use App\Notifications\Prenotazioni\RifiutataNotification;
use App\Notifications\Prenotazioni\SaldoDaPagareNotification;
use App\Policies\PrenotazionePolicy;
use App\Services\Asd\CarnetService;
use App\Services\Calendario\CalendarioAperture;
use App\Services\Economia\PrimaNotaService;
use App\Services\EventiVita\VitaSocialeService;
use App\Services\Prenotazioni\Contracts\GestiscePagamentoPrenotazione;
use App\Support\OraItaliana;
use Carbon\CarbonInterface;
use Illuminate\Notifications\Notification as NotificationMessage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * Macchina a stati delle prenotazioni eventi (docs/PIANO-PRENOTAZIONI.md).
 *
 * Stati: in_approvazione · in_attesa_pagamento · confermata · lista_attesa
 * · annullata · scaduta.
 *
 * Eventi con richiede_approvazione (docs/PIANO-ISCRIZIONI.md): la creazione
 * (e la promozione dalla lista d'attesa) produce 'in_approvazione' — posti
 * riservati, NESSUNA scadenza — e il flusso di pagamento parte solo dopo
 * approva(); rifiuta() annulla con motivo e promuove la lista d'attesa.
 *
 * Concorrenza (regola unica del piano): ogni operazione che consuma o
 * rilascia posti gira in DB::transaction acquisendo PRIMA lockForUpdate()
 * sulla riga `eventi` (mutex per-evento); il conteggio dei posti occupati
 * è sempre SUM(posti) WHERE stato IN (confermata, in_attesa_pagamento)
 * rifatto DENTRO il lock. Nessun contatore denormalizzato.
 *
 * Le notifiche NON vengono mai inviate dentro la transazione: i metodi
 * interni le accodano e i metodi pubblici le smaltiscono dopo il commit
 * (hook protetti notifica*(), collegati alle Notification nella fase
 * Rifiniture).
 */
class PrenotazioneService implements GestiscePagamentoPrenotazione
{
    /** Finestra di pagamento alla creazione di una prenotazione a pagamento. */
    public const MINUTI_FINESTRA_PAGAMENTO = 30;

    /** Finestra di pagamento dedicata ai promossi dalla lista d'attesa. */
    public const ORE_FINESTRA_PROMOZIONE = 24;

    /** Il limite per prenotazione vale per chi prenota dal sito; la segreteria arriva fin qui. */
    public const POSTI_SEGRETERIA = 50;

    /** Il saldo si ricorda da una settimana prima della sua data. */
    private const GIORNI_PROMEMORIA_SALDO = 7;

    /** Un evento si segna annullato o rinviato fino a una settimana dopo la sua fine. */
    public const GIORNI_CAMBIO_EVENTO = 7;

    /** Promemoria evento: prenotazioni confermate con evento tra 24h e 48h. */
    public const ORE_PROMEMORIA_MIN = 24;

    public const ORE_PROMEMORIA_MAX = 48;

    /**
     * Notifiche accodate dentro la transazione, inviate dopo il commit.
     *
     * @var list<array{0: string, 1: Prenotazione}>
     */
    protected array $notifichePendenti = [];

    // ------------------------------------------------------------------
    // Creazione
    // ------------------------------------------------------------------

    /**
     * Crea una prenotazione per l'account sull'evento.
     *
     * Esiti (decisi DENTRO il mutex per-evento):
     * - posti disponibili + evento gratuito  → confermata;
     * - posti disponibili + evento a pagamento → in_attesa_pagamento
     *   (posti riservati, scadenza now+30');
     * - evento pieno + lista d'attesa attiva → lista_attesa;
     * - evento pieno + lista d'attesa disattivata → PrenotazioneException.
     *
     * Se l'evento ha tariffe, i posti sono la somma di quelle scelte.
     *
     * @param  array<string, int>  $tariffe  tariffa_id => quantità
     * @param  array{partecipanti: list<array{nome: string, cognome: string, codice_fiscale: string|null, data_nascita: string|null, tariffa_id: string|null}>, telefono: string|null, versione: string|null}|null  $dati  di chi partecipa, se l'evento li chiede
     *
     * @throws PrenotazioneException
     */
    public function crea(Account $account, Evento $evento, int $posti = 1, ?Tutela $tutela = null, array $tariffe = [], ?array $dati = null): Prenotazione
    {
        if ($account->associazione_id !== $evento->associazione_id) {
            throw PrenotazioneException::tenantNonCoerente();
        }

        $prenotazione = DB::transaction(function () use ($account, $evento, $posti, $tutela, $tariffe, $dati): Prenotazione {
            // Mutex per-evento: tutte le decisioni sui posti avvengono qui dentro.
            // Viene prima di ogni lettura: una SELECT semplice fisserebbe la
            // fotografia dei dati prima del lock e i posti presi nel frattempo
            // non si vedrebbero
            $evento = $this->lockEvento($evento->id);

            $socioTutelato = null;
            if ($tutela !== null) {
                $rapporto = Tutela::attivePer($account)->lockForUpdate()->find($tutela->id);
                $socioTutelato = $rapporto?->socio;
                if ($socioTutelato === null || ! $socioTutelato->isAttivo() || $posti !== 1) {
                    throw PrenotazioneException::nonAutorizzato();
                }
            }

            // Evento eliminato mentre la richiesta attendeva il lock (il
            // lock non applica il filtro del cestino): non prenotabile
            if ($evento->trashed() || ! $evento->isPrenotabile()) {
                throw PrenotazioneException::eventoNonPrenotabile();
            }

            // Evento riservato ai soci (f.10 piano Vita sociale): prenotabile
            // solo da account collegati a un socio Attivo del tenant
            if ($evento->isRiservatoAiSoci()
                && $socioTutelato === null && ! VitaSocialeService::accountAbilitatoSoloSoci($account)) {
                throw PrenotazioneException::riservatoAiSoci();
            }

            ['posti' => $posti, 'righe' => $righe] = app(TariffeEvento::class)->componi($evento, $posti, $tariffe, $socioTutelato !== null || VitaSocialeService::accountAbilitatoSoloSoci($account));
            if ($socioTutelato !== null && $posti !== 1) {
                throw PrenotazioneException::nonAutorizzato();
            }

            $maxPosti = max(1, (int) $evento->max_posti_per_prenotazione);

            if ($posti < 1 || $posti > $maxPosti) {
                throw PrenotazioneException::postiNonValidi($maxPosti);
            }

            // Doppia prenotazione attiva (confermata/in attesa/lista d'attesa)
            // sullo stesso account+evento: bloccata, check dentro la transazione
            $giaPrenotato = Prenotazione::query()
                ->withoutGlobalScope('associazione')
                ->where('evento_id', $evento->id)
                ->when($socioTutelato ?? $account->socio,
                    fn ($query, $socio) => $query->delSocio($socio),
                    fn ($query) => $query->where('account_id', $account->id)->whereNull('socio_tutelato_id'))
                ->whereIn('stato', [
                    ...Prenotazione::STATI_ATTIVI,
                    Prenotazione::STATO_LISTA_ATTESA,
                ])
                ->exists();

            if ($giaPrenotato) {
                throw PrenotazioneException::doppiaPrenotazione();
            }

            return $this->registra($evento, $account, $socioTutelato, $posti, $righe, $dati);
        });

        $this->inviaNotifichePendenti();

        return $prenotazione;
    }

    /**
     * La segreteria prenota per un socio, anche senza account (#404): decide
     * lei entro quando si paga, e vale anche a iscrizioni chiuse. Con un
     * account, suo o di chi ne ha la tutela, è come se avesse prenotato da sé.
     *
     * @param  array<string, int>  $tariffe  tariffa_id => quantità
     *
     * @throws PrenotazioneException
     */
    public function creaPerSocio(Evento $evento, Socio $socio, Utente $utente, int $posti = 1, array $tariffe = [], ?CarbonInterface $entro = null): Prenotazione
    {
        if ($socio->associazione_id !== $evento->associazione_id) {
            throw PrenotazioneException::tenantNonCoerente();
        }
        $prenotazione = DB::transaction(function () use ($evento, $socio, $utente, $posti, $tariffe, $entro): Prenotazione {
            $evento = $this->lockEvento($evento->id);
            if ($evento->trashed() || ! $evento->accettaDallaSegreteria()) {
                throw PrenotazioneException::eventoNonPrenotabile();
            }
            $attivo = $socio->isAttivo();
            if ($evento->isRiservatoAiSoci() && ! $attivo) {
                throw PrenotazioneException::soloSociAttivi();
            }
            ['posti' => $posti, 'righe' => $righe] = app(TariffeEvento::class)->componi($evento, $posti, $tariffe, $attivo);
            if ($posti < 1 || $posti > self::POSTI_SEGRETERIA) {
                throw PrenotazioneException::postiNonValidi(self::POSTI_SEGRETERIA);
            }
            if (Prenotazione::query()->withoutGlobalScopes()->where('evento_id', $evento->id)->delSocio($socio)
                ->whereIn('stato', [...Prenotazione::STATI_ATTIVI, Prenotazione::STATO_LISTA_ATTESA])->exists()) {
                throw PrenotazioneException::socioGiaPrenotato();
            }

            $suo = Account::forAssociazione($socio->associazione_id)->where('socio_id', $socio->id)->where('attivo', true)->first();
            $tutela = $suo === null ? Tutela::perSocio($socio) : null;
            $account = $tutela === null ? $suo : Account::forAssociazione($socio->associazione_id)->find($tutela->account_id);
            $dati = $evento->chiedeDati() ? app(DatiPartecipanti::class)->dallaScheda($socio, $evento, $posti, $righe) : null;

            return $this->registra($evento, $account, $suo === null ? $socio : null, $posti, $righe, $dati, $utente, $entro);
        });

        $this->inviaNotifichePendenti();

        return $prenotazione;
    }

    /**
     * Posti, prezzo e stato di una prenotazione nuova, sotto il mutex
     * dell'evento e dopo i controlli di chi chiama.
     *
     * @param  list<array{tariffa_id: string|null, nome: string, prezzo: float, quantita: int, extra: bool}>  $righe
     * @param  array{partecipanti: list<array{nome: string, cognome: string, codice_fiscale: string|null, data_nascita: string|null, tariffa_id: string|null}>, telefono: string|null, versione: string|null}|null  $dati
     */
    private function registra(Evento $evento, ?Account $account, ?Socio $socioTutelato, int $posti, array $righe, ?array $dati, ?Utente $segreteria = null, ?CarbonInterface $entro = null): Prenotazione
    {
        // Anche per la lista d'attesa: la promozione non ripassa dal modulo
        // (la segreteria non può confermare di aver letto al posto del socio)
        if ($segreteria === null) {
            app(DatiPartecipanti::class)->controlla($evento, $posti, $righe, $dati);
        }

        // Prezzi del momento della prenotazione
        $importo = round($righe === []
            ? (float) $evento->prezzo * $posti
            : array_sum(array_map(fn (array $r) => $r['prezzo'] * $r['quantita'], $righe)), 2);
        $aPagamento = $importo > 0;
        $disponibili = $this->postiDisponibiliLocked($evento);

        if ($disponibili === null || $posti <= $disponibili) {
            if ($evento->richiede_approvazione && $segreteria === null) {
                // Posti riservati, NESSUNA scadenza: l'eventuale pagamento
                // parte solo dopo l'approvazione dell'admin
                $stato = Prenotazione::STATO_IN_APPROVAZIONE;
                $scadenzaPagamento = null;
            } else {
                $stato = $aPagamento
                    ? Prenotazione::STATO_IN_ATTESA_PAGAMENTO
                    : Prenotazione::STATO_CONFERMATA;
                $scadenzaPagamento = $aPagamento
                    ? ($entro ?? now()->addMinutes(self::MINUTI_FINESTRA_PAGAMENTO))
                    : null;
            }
        } elseif ($evento->lista_attesa_attiva) {
            $stato = Prenotazione::STATO_LISTA_ATTESA;
            // Il termine scelto dalla segreteria vale quando si libera il posto
            $scadenzaPagamento = $aPagamento ? $entro : null;
        } else {
            throw PrenotazioneException::postiEsauriti();
        }

        $approvata = $segreteria !== null && $evento->richiede_approvazione && $stato !== Prenotazione::STATO_LISTA_ATTESA;
        $prenotazione = Prenotazione::create([
            'associazione_id' => $evento->associazione_id,
            'evento_id' => $evento->id,
            'account_id' => $account?->id,
            'socio_tutelato_id' => $socioTutelato?->id,
            'codice' => $this->generaCodiceUnivoco($evento->associazione_id),
            'qr_token' => Prenotazione::generaQrToken(),
            'stato' => $stato,
            'posti' => $posti,
            // Con le tariffe è una media: il dettaglio sta nelle righe
            'prezzo_unitario' => round($importo / $posti, 2),
            'importo_totale' => $importo,
            'scadenza_pagamento_at' => $scadenzaPagamento,
            'approvata_at' => $approvata ? now() : null,
            'approvata_da' => $approvata ? $segreteria->id : null,
        ]);
        foreach ($righe as $riga) {
            $prenotazione->righe()->create($riga + ['associazione_id' => $evento->associazione_id]);
        }
        app(DatiPartecipanti::class)->salva($prenotazione, $evento, $righe, $dati);
        $this->dividiPagamento($prenotazione, $evento);

        $this->accodaNotifica(match ($stato) {
            Prenotazione::STATO_CONFERMATA => 'notificaConfermata',
            Prenotazione::STATO_IN_ATTESA_PAGAMENTO => 'notificaInAttesaPagamento',
            Prenotazione::STATO_IN_APPROVAZIONE => 'notificaInApprovazione',
            default => 'notificaInListaAttesa',
        }, $prenotazione);

        // Richiesta da approvare: avviso anche agli admin del tenant
        if ($stato === Prenotazione::STATO_IN_APPROVAZIONE) {
            $this->accodaNotifica('notificaDaApprovare', $prenotazione);
        }

        // L'evento ha appena raggiunto la capienza (questa prenotazione
        // ha consumato esattamente gli ultimi posti): avviso agli admin
        if ($disponibili !== null && $disponibili > 0 && $posti === $disponibili) {
            $this->accodaNotifica('notificaEventoEsaurito', $prenotazione);
        }

        return $prenotazione;
    }

    // ------------------------------------------------------------------
    // Approvazione admin (eventi con richiede_approvazione)
    // ------------------------------------------------------------------

    /**
     * Approva una prenotazione 'in_approvazione' (azione admin).
     *
     * Esiti (decisi DENTRO il mutex per-evento):
     * - evento gratuito → confermata;
     * - evento a pagamento → in_attesa_pagamento con la finestra standard
     *   di 30 minuti (il flusso di pagamento parte ORA, non alla creazione).
     *
     * I posti erano già riservati dall'in_approvazione: nessun nuovo
     * consumo, nessuna promozione.
     *
     * @throws PrenotazioneException
     */
    public function approva(Prenotazione $prenotazione, Utente $utente): Prenotazione
    {
        $this->verificaTenantAttore($prenotazione, $utente);

        $risultato = DB::transaction(function () use ($prenotazione, $utente): Prenotazione {
            // Ordine di lock unico: evento, poi prenotazione
            $evento = $this->lockEvento($prenotazione->evento_id);

            $prenotazione = Prenotazione::query()
                ->withoutGlobalScope('associazione')
                ->whereKey($prenotazione->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($prenotazione->stato !== Prenotazione::STATO_IN_APPROVAZIONE) {
                throw PrenotazioneException::nonInApprovazione();
            }

            $aPagamento = (float) $prenotazione->importo_totale > 0;

            $prenotazione->forceFill([
                'stato' => $aPagamento
                    ? Prenotazione::STATO_IN_ATTESA_PAGAMENTO
                    : Prenotazione::STATO_CONFERMATA,
                'scadenza_pagamento_at' => $aPagamento
                    ? $this->termine($prenotazione, now()->addMinutes(self::MINUTI_FINESTRA_PAGAMENTO))
                    : null,
                'approvata_at' => now(),
                'approvata_da' => $utente->id,
            ])->save();
            $this->dividiPagamento($prenotazione, $evento);

            $this->accodaNotifica(
                $aPagamento ? 'notificaInAttesaPagamento' : 'notificaConfermata',
                $prenotazione
            );

            return $prenotazione;
        });

        $this->inviaNotifichePendenti();

        return $risultato;
    }

    /**
     * Rifiuta una prenotazione 'in_approvazione' (azione admin, motivo
     * obbligatorio): passa ad annullata e i posti rilasciati promuovono
     * la lista d'attesa (FIFO stretto) nella stessa transazione/lock.
     *
     * @throws PrenotazioneException
     */
    public function rifiuta(Prenotazione $prenotazione, Utente $utente, string $motivo): Prenotazione
    {
        $this->verificaTenantAttore($prenotazione, $utente);

        $risultato = DB::transaction(function () use ($prenotazione, $motivo): Prenotazione {
            // Lock SEMPRE prima sull'evento (ordine unico anti-deadlock)...
            $evento = $this->lockEvento($prenotazione->evento_id);

            // ...poi rilettura della prenotazione sotto lock (stato fresco)
            $prenotazione = Prenotazione::query()
                ->withoutGlobalScope('associazione')
                ->whereKey($prenotazione->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($prenotazione->stato !== Prenotazione::STATO_IN_APPROVAZIONE) {
                throw PrenotazioneException::nonInApprovazione();
            }

            $prenotazione->forceFill([
                'stato' => Prenotazione::STATO_ANNULLATA,
                'motivo_rifiuto' => $motivo,
                'annullata_at' => now(),
                'motivo_annullamento' => 'Richiesta non approvata: '.$motivo,
            ])->save();

            $this->accodaNotifica('notificaRifiutata', $prenotazione);

            // L'in_approvazione consumava posti: il rilascio promuove la coda
            $this->promuovi($evento);

            return $prenotazione;
        });

        $this->inviaNotifichePendenti();

        return $risultato;
    }

    /**
     * L'admin può operare solo sulle prenotazioni del proprio tenant
     * (il super_admin, senza associazione, su tutte).
     *
     * @throws PrenotazioneException
     */
    protected function verificaTenantAttore(Prenotazione $prenotazione, Utente $utente): void
    {
        if ($utente->associazione_id !== null
            && $utente->associazione_id !== $prenotazione->associazione_id) {
            throw PrenotazioneException::tenantNonCoerente();
        }
    }

    // ------------------------------------------------------------------
    // Annullamento
    // ------------------------------------------------------------------

    /**
     * Annulla una prenotazione.
     *
     * Regole (piano):
     * - account (proprietario): in_attesa_pagamento e lista_attesa sempre;
     *   confermata solo entro data_evento − annullamento_entro_ore e senza
     *   check-in;
     * - admin (Utente): sempre, anche oltre il termine o dopo il check-in;
     * - annullata/scaduta: mai (transizione non ammessa).
     *
     * Se la prenotazione consumava posti, il rilascio promuove la lista
     * d'attesa (FIFO stretto) nella stessa transazione/lock.
     *
     * @throws PrenotazioneException
     */
    public function annulla(Prenotazione $prenotazione, Account|Utente|null $attore, ?string $motivo = null): Prenotazione
    {
        $risultato = DB::transaction(function () use ($prenotazione, $attore, $motivo): Prenotazione {
            // Lock SEMPRE prima sull'evento (ordine unico anti-deadlock)...
            $evento = $this->lockEvento($prenotazione->evento_id);

            // ...poi rilettura della prenotazione sotto lock (stato fresco)
            $prenotazione = Prenotazione::query()
                ->withoutGlobalScope('associazione')
                ->whereKey($prenotazione->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->verificaAnnullabile($prenotazione, $evento, $attore);

            $consumavaPosti = $prenotazione->isAttiva();
            // Chi rinuncia alla nuova data di un evento rinviato non annulla
            // per scelta sua: ciò che ha versato va restituito, acconto compreso
            $rinuncia = ! $attore instanceof Utente && $this->rispondeAlRinvio($prenotazione, $evento);

            $prenotazione->forceFill([
                'stato' => Prenotazione::STATO_ANNULLATA,
                'annullata_at' => now(),
                'motivo_annullamento' => $motivo ?? match (true) {
                    $rinuncia => 'Rinuncia dopo il rinvio dell\'evento',
                    $attore instanceof Utente => "Annullata dall'amministrazione",
                    default => "Annullata dall'utente",
                },
            ] + ($rinuncia ? ['rinvio_risposta' => Prenotazione::RINVIO_RINUNCIA, 'rinvio_risposta_at' => now()] : []))->save();
            if ($rinuncia) {
                app(RimborsiPrenotazioni::class)->prepara($prenotazione, 'Rinuncia dopo il rinvio');
            }

            $this->accodaNotifica('notificaAnnullata', $prenotazione);

            // Rilascio posti → promozione lista d'attesa (stesso lock)
            if ($consumavaPosti) {
                $this->promuovi($evento);
            }

            return $prenotazione;
        });

        $this->inviaNotifichePendenti();

        return $risultato;
    }

    /**
     * Elimina (soft delete) un evento dell'organizzazione (singolo o
     * occorrenza di una serie): le prenotazioni ancora aperte (confermate,
     * riservate, in approvazione, in lista d'attesa) vengono annullate con
     * notifica, così il biglietto non resta "valido" per una data che non
     * esiste più. Nessuna promozione della lista d'attesa: anche la coda
     * viene annullata.
     *
     * Annullamento ed eliminazione avvengono nella stessa transazione sotto
     * il mutex per-evento: una prenotazione concorrente attende il lock e
     * trova l'evento già nel cestino (crea() la rifiuta), invece di
     * confermarsi tra l'annullamento e il soft delete. Le notifiche partono
     * dopo il commit.
     *
     * Un evento già svolto viene eliminato senza toccare le prenotazioni:
     * restano come storico delle presenze. Ritorna il numero di
     * prenotazioni annullate.
     */
    public function eliminaEvento(Evento $evento): int
    {
        // Titolo e data nel motivo: restano leggibili nello storico della
        // prenotazione anche quando l'evento non è più visibile (cestino)
        $motivo = 'Evento "'.$evento->titolo.'"'
            .' del '.$evento->data_evento->format('d/m/Y H:i')
            ." annullato dall'organizzazione";

        $annullate = DB::transaction(function () use ($evento, $motivo): int {
            $bloccato = $this->lockEvento($evento->id);
            $fine = $bloccato->data_fine ?? $bloccato->data_evento;
            $annullate = $fine->lt(OraItaliana::adesso()) ? 0 : $this->annullaAperte($bloccato, $motivo, 'Evento eliminato')->count();

            $evento->delete();

            return $annullate;
        });

        $this->inviaNotifichePendenti();

        return $annullate;
    }

    /**
     * Annulla le prenotazioni aperte di un evento che non si fa, senza
     * promuovere la coda, e mette fra i rimborsi ciò che era già versato.
     * Da chiamare sotto il lock dell'evento.
     *
     * @return Collection<int, Prenotazione>
     */
    private function annullaAperte(Evento $evento, string $motivo, string $motivoRimborso): Collection
    {
        $rimborsi = app(RimborsiPrenotazioni::class);
        $aperte = Prenotazione::query()
            ->withoutGlobalScope('associazione')
            ->where('evento_id', $evento->id)
            ->whereNotIn('stato', [Prenotazione::STATO_ANNULLATA, Prenotazione::STATO_SCADUTA])
            ->lockForUpdate()
            ->get();

        foreach ($aperte as $prenotazione) {
            $prenotazione->forceFill([
                'stato' => Prenotazione::STATO_ANNULLATA,
                'annullata_at' => $evento->annullato_at ?? now(),
                'motivo_annullamento' => $motivo,
            ])->save();
            $rimborsi->prepara($prenotazione, $motivoRimborso);

            $this->accodaNotifica('notificaAnnullata', $prenotazione);
        }

        return $aperte;
    }

    // ------------------------------------------------------------------
    // Evento annullato o rinviato
    // ------------------------------------------------------------------

    /**
     * Annulla un evento lasciandolo dov'è, con l'avviso. Le prenotazioni
     * aperte si annullano, ciò che era versato va fra i rimborsi da fare, gli
     * ingressi dei carnet già scalati tornano ai soci. Agisce solo su questa
     * data: le altre della serie o del corso restano. Non si torna indietro,
     * perché chi aveva prenotato ha già ricevuto l'avviso.
     *
     * @return array{prenotazioni: int, rimborsi: int, avvisi: int, ingressi: int}
     *
     * @throws PrenotazioneException
     */
    public function annullaEvento(Evento $evento, string $avviso, Utente $utente, bool $avvisaSoci = true): array
    {
        $esito = DB::transaction(function () use ($evento, $avviso, $utente, $avvisaSoci): array {
            $bloccato = $this->lockEvento($evento->id);
            $this->verificaModificabile($bloccato);
            $avvisi = app(AvvisiCambioEvento::class);
            $soci = $avvisaSoci ? $avvisi->soci($bloccato) : null;

            $bloccato->update(['annullato_at' => now(), 'avviso_cambio' => $avviso]);
            $aperte = $this->annullaAperte($bloccato, 'Evento annullato: '.$avviso, 'Evento annullato');

            return [
                'prenotazioni' => $aperte->count(),
                'rimborsi' => RimborsoPrenotazione::query()->withoutGlobalScopes()->whereIn('prenotazione_id', $aperte->pluck('id'))->count(),
                'ingressi' => app(CarnetService::class)->restituisciPerLezione($bloccato, $utente),
                'avvisi' => $soci === null ? 0 : $avvisi->accoda($bloccato, $soci),
            ];
        });

        $this->inviaNotifichePendenti();

        return $esito;
    }

    /**
     * Sposta l'evento a una nuova data. Le prenotazioni restano e ognuno ha
     * tempo fino al termine per confermare o rinunciare: chi non risponde
     * tiene il suo posto. Senza una nuova fine resta la durata di prima.
     *
     * @return array{prenotazioni: int, avvisi: int}
     *
     * @throws PrenotazioneException
     */
    public function rinviaEvento(Evento $evento, CarbonInterface $inizio, ?CarbonInterface $fine, CarbonInterface $entro, ?string $avviso, bool $avvisaSoci = true): array
    {
        $esito = DB::transaction(function () use ($evento, $inizio, $fine, $entro, $avviso, $avvisaSoci): array {
            $bloccato = $this->lockEvento($evento->id);
            $this->verificaModificabile($bloccato);
            $prenotazioni = Prenotazione::query()->withoutGlobalScope('associazione')->where('evento_id', $bloccato->id)
                ->whereNotIn('stato', [Prenotazione::STATO_ANNULLATA, Prenotazione::STATO_SCADUTA])->lockForUpdate()->get();
            // Un biglietto già usato non varrebbe per la nuova data
            if ($prenotazioni->contains(fn (Prenotazione $p) => $p->checkin_at !== null)) {
                throw PrenotazioneException::rinvioConIngressi();
            }
            // A lezione si entra anche con la tessera o con l'appello, senza biglietto
            if ($bloccato->corso_id !== null && EventoPartecipante::allTenants()->where('evento_id', $bloccato->id)
                ->where('stato_partecipazione', EventoPartecipante::STATO_CONFERMATO)->exists()) {
                throw PrenotazioneException::rinvioConPresenze();
            }
            if ($fine === null && $bloccato->data_fine?->gt($bloccato->data_evento)) {
                $fine = Carbon::instance($inizio)->addMinutes((int) $bloccato->data_evento->diffInMinutes($bloccato->data_fine));
            }
            $avvisi = app(AvvisiCambioEvento::class);
            // Prima di spostarla: per una lezione conta chi frequenta quel giorno
            $soci = $avvisaSoci ? $avvisi->soci($bloccato) : null;

            $bloccato->update([
                'data_evento' => $inizio,
                'data_fine' => $fine,
                'rinviato_dal' => $bloccato->data_evento,
                'rinviato_at' => now(),
                'rinvio_entro' => $entro,
                'avviso_cambio' => $avviso,
            ]);
            foreach ($prenotazioni as $prenotazione) {
                $prenotazione->forceFill(['rinvio_risposta' => Prenotazione::RINVIO_ATTESA, 'rinvio_risposta_at' => null])->save();
                $this->accodaNotifica('notificaRinviata', $prenotazione);
            }

            return ['prenotazioni' => $prenotazioni->count(), 'avvisi' => $soci === null ? 0 : $avvisi->accoda($bloccato, $soci)];
        });

        $this->inviaNotifichePendenti();

        return $esito;
    }

    /**
     * Conferma della nuova data; la rinuncia passa da annulla(). Fino al
     * termine chi ha confermato può ancora rinunciare.
     *
     * @throws PrenotazioneException
     */
    public function confermaRinvio(Prenotazione $prenotazione): void
    {
        DB::transaction(function () use ($prenotazione): void {
            $evento = $this->lockEvento($prenotazione->evento_id);
            $bloccata = Prenotazione::query()->withoutGlobalScope('associazione')->whereKey($prenotazione->id)->lockForUpdate()->firstOrFail();
            if (! $this->rispondeAlRinvio($bloccata, $evento)) {
                throw PrenotazioneException::rinvioChiuso();
            }
            $bloccata->forceFill(['rinvio_risposta' => Prenotazione::RINVIO_CONFERMA, 'rinvio_risposta_at' => now()])->save();
        });
    }

    /** La prenotazione aspetta (o può ancora cambiare) la risposta al rinvio. */
    public function rispondeAlRinvio(Prenotazione $prenotazione, Evento $evento): bool
    {
        return $prenotazione->rinvio_risposta !== null
            && ! in_array($prenotazione->stato, [Prenotazione::STATO_ANNULLATA, Prenotazione::STATO_SCADUTA], true)
            && ! $evento->trashed() && $evento->rinvioAperto();
    }

    /** @throws PrenotazioneException */
    private function verificaModificabile(Evento $evento): void
    {
        if ($evento->trashed() || $evento->isAnnullato()) {
            throw PrenotazioneException::eventoGiaAnnullato();
        }
        if (! self::cambioAmmesso($evento)) {
            throw PrenotazioneException::eventoTroppoVecchio(self::GIORNI_CAMBIO_EVENTO);
        }
    }

    /** Una festa saltata si segna anche il giorno dopo, non mesi dopo: resterebbe senza presenze un evento svolto. */
    public static function cambioAmmesso(Evento $evento): bool
    {
        return ($evento->data_fine ?? $evento->data_evento)->gt(OraItaliana::adesso()->subDays(self::GIORNI_CAMBIO_EVENTO));
    }

    /**
     * @throws PrenotazioneException
     */
    protected function verificaAnnullabile(Prenotazione $prenotazione, Evento $evento, Account|Utente|null $attore): void
    {
        if (in_array($prenotazione->stato, [Prenotazione::STATO_ANNULLATA, Prenotazione::STATO_SCADUTA], true)) {
            throw PrenotazioneException::nonAnnullabile(__('È già annullata o scaduta.'));
        }

        // Admin: sempre (rimborsi manuali in v1)
        if ($attore instanceof Utente) {
            return;
        }

        // Senza account si rinuncia solo a un rinvio, dal link personale dell'email
        if ($attore === null ? $prenotazione->account_id !== null || ! $this->rispondeAlRinvio($prenotazione, $evento) : ! app(PrenotazionePolicy::class)->annulla($attore, $prenotazione)) {
            throw PrenotazioneException::nonAutorizzato();
        }

        if ($prenotazione->checkin_at !== null) {
            throw PrenotazioneException::nonAnnullabile(__('Il check-in è già stato effettuato.'));
        }

        // Rinuncia a un rinvio: vale il suo termine, non quello di annullamento
        if ($this->rispondeAlRinvio($prenotazione, $evento)) {
            return;
        }

        if (in_array($prenotazione->stato, [Prenotazione::STATO_CONFERMATA, Prenotazione::STATO_ACCONTO_PAGATO], true)) {
            $ore = (int) $evento->annullamento_entro_ore;
            $termine = $evento->data_evento->copy()->subHours($ore);

            if (OraItaliana::adesso()->greaterThan($termine)) {
                throw PrenotazioneException::annullamentoOltreTermine($ore);
            }
        }
    }

    // ------------------------------------------------------------------
    // Scadenza pagamenti (scheduler, ogni minuto)
    // ------------------------------------------------------------------

    /**
     * Marca 'scaduta' ogni in_attesa_pagamento con finestra superata e
     * promuove la lista d'attesa sui posti rilasciati. Una transazione
     * (con mutex) per evento. Ritorna il numero di prenotazioni scadute.
     */
    public function scadiPagamenti(): int
    {
        $eventoIds = Prenotazione::allTenants()
            ->pagamentoScaduto()
            ->distinct()
            ->pluck('evento_id');

        $totale = 0;

        foreach ($eventoIds as $eventoId) {
            $totale += DB::transaction(function () use ($eventoId): int {
                $evento = $this->lockEvento($eventoId);

                $scadute = Prenotazione::query()
                    ->withoutGlobalScope('associazione')
                    ->where('evento_id', $evento->id)
                    ->pagamentoScaduto()
                    ->lockForUpdate()
                    ->get();

                foreach ($scadute as $prenotazione) {
                    $prenotazione->forceFill(['stato' => Prenotazione::STATO_SCADUTA])->save();
                    $this->accodaNotifica('notificaPagamentoScaduto', $prenotazione);
                }

                if ($scadute->isNotEmpty()) {
                    $this->promuovi($evento);
                }

                return $scadute->count();
            });

            $this->inviaNotifichePendenti();
        }

        return $totale;
    }

    // ------------------------------------------------------------------
    // Promozione lista d'attesa
    // ------------------------------------------------------------------

    /**
     * Promuove la lista d'attesa di un evento (entry point standalone,
     * es. azione admin "promuovi"): apre transazione + mutex e delega
     * alla promozione interna.
     *
     * @return list<Prenotazione> le prenotazioni promosse
     */
    public function promuoviListaAttesa(string $eventoId): array
    {
        $promosse = DB::transaction(function () use ($eventoId): array {
            return $this->promuovi($this->lockEvento($eventoId));
        });

        $this->inviaNotifichePendenti();

        return $promosse;
    }

    /**
     * Promozione FIFO STRETTO: scorre la coda in ordine di arrivo e si
     * ferma al PRIMO che non entra nei posti rimasti (anche se uno
     * successivo più piccolo entrerebbe). Gratuito → confermata;
     * a pagamento → in_attesa_pagamento con finestra dedicata di 24h.
     * Eventi con richiede_approvazione: i promossi vanno in_approvazione
     * (posti riservati, nessuna scadenza, esito dopo la revisione admin).
     *
     * DEVE girare dentro una transazione che detiene già il lock
     * sulla riga eventi.
     *
     * @return list<Prenotazione>
     */
    protected function promuovi(Evento $evento): array
    {
        $coda = Prenotazione::query()
            ->withoutGlobalScope('associazione')
            ->where('evento_id', $evento->id)
            ->where('stato', Prenotazione::STATO_LISTA_ATTESA)
            ->orderBy('created_at')
            ->orderBy('id') // tie-break deterministico a parità di istante
            ->lockForUpdate()
            ->get();

        if ($coda->isEmpty()) {
            return [];
        }

        $occupati = $this->postiOccupatiLocked($evento);
        $promosse = [];

        foreach ($coda as $candidata) {
            if ($evento->capienza !== null && $occupati + $candidata->posti > $evento->capienza) {
                break; // FIFO stretto: il primo che non entra blocca la coda
            }

            $aPagamento = (float) $candidata->importo_totale > 0;

            if ($evento->richiede_approvazione) {
                // L'uscita dalla coda non salta la revisione: posti riservati,
                // il pagamento parte solo dopo l'approvazione
                $candidata->forceFill([
                    'stato' => Prenotazione::STATO_IN_APPROVAZIONE,
                    'promossa_at' => now(),
                ])->save();
            } else {
                $candidata->forceFill([
                    'stato' => $aPagamento
                        ? Prenotazione::STATO_IN_ATTESA_PAGAMENTO
                        : Prenotazione::STATO_CONFERMATA,
                    'promossa_at' => now(),
                    // Se la scadenza cade in un giorno in cui la sede dell'evento
                    // è chiusa slitta al primo giorno aperto, stessa ora (#35)
                    'scadenza_pagamento_at' => $aPagamento
                        ? $this->termine($candidata, app(CalendarioAperture::class)->slittaSeChiuso(
                            now()->addHours(self::ORE_FINESTRA_PROMOZIONE),
                            $evento->sede_id,
                            $evento->associazione_id,
                        ))
                        : null,
                ])->save();
                $this->dividiPagamento($candidata, $evento);
            }

            $occupati += $candidata->posti;
            $promosse[] = $candidata;

            if ($evento->richiede_approvazione) {
                $this->accodaNotifica('notificaInApprovazione', $candidata);
                $this->accodaNotifica('notificaDaApprovare', $candidata);
            } else {
                $this->accodaNotifica('notificaPromozioneListaAttesa', $candidata);
            }
        }

        return $promosse;
    }

    /** Il termine scelto dalla segreteria, se è più lontano di quello che darebbe il sito. */
    private function termine(Prenotazione $prenotazione, CarbonInterface $delSito): CarbonInterface
    {
        $scelto = $prenotazione->scadenza_pagamento_at;

        return $scelto !== null && $scelto->gt($delSito) ? $scelto : $delSito;
    }

    // ------------------------------------------------------------------
    // Pagamento completato (webhook / return URL)
    // ------------------------------------------------------------------

    /**
     * Conferma una prenotazione a pagamento avvenuto. Idempotente: se la
     * prenotazione è già pagata il webhook viene ack-ato senza effetti
     * (replay sicuro). Pagamento arrivato su una prenotazione già SCADUTA
     * → riconferma se i posti ci sono ancora, altrimenti l'incasso va fra i
     * pagamenti da verificare (incassoSenzaPosto). Se però l'evento è stato
     * eliminato (cestino) o annullato la prenotazione non viene riconfermata:
     * resta annullata con l'incasso registrato e il rimborso da fare.
     *
     * Ritorna null solo se la prenotazione non esiste per quel tenant
     * (il chiamante ack-a comunque il webhook).
     */
    public function onPagamentoCompletato(
        string $prenotazioneId,
        string $associazioneId,
        string $gateway,
        string $transactionId,
        ?string $pagataDaAccountId = null,
    ): ?Prenotazione {
        // Fuori dalla transazione: una SELECT semplice prima del lock fisserebbe la fotografia
        // dei dati, e i posti presi nel frattempo non si vedrebbero
        $eventoId = Prenotazione::allTenants()->where('associazione_id', $associazioneId)->whereKey($prenotazioneId)->value('evento_id');
        if ($eventoId === null) {
            Log::warning('PrenotazioneService: pagamento per prenotazione inesistente', [
                'prenotazione_id' => $prenotazioneId,
                'associazione_id' => $associazioneId,
                'gateway' => $gateway,
            ]);

            return null;
        }

        $risultato = DB::transaction(function () use ($eventoId, $prenotazioneId, $gateway, $transactionId, $pagataDaAccountId): Prenotazione {
            // Ordine di lock unico: evento, poi prenotazione
            $evento = $this->lockEvento($eventoId);

            $prenotazione = Prenotazione::query()
                ->withoutGlobalScope('associazione')
                ->whereKey($prenotazioneId)
                ->lockForUpdate()
                ->firstOrFail();

            // Idempotenza (webhook replay): già pagata → ack senza effetti
            if ($prenotazione->pagata_at !== null) {
                return $prenotazione;
            }

            if ($this->incassoSenzaPosto($prenotazione, $evento, (float) $prenotazione->importo_totale, $gateway, $transactionId)) {
                return $prenotazione;
            }

            $dati = [
                'gateway' => $gateway,
                'gateway_transaction_id' => $transactionId,
                'pagata_at' => now(),
                'pagata_da_account_id' => $pagataDaAccountId,
            ];

            $this->applicaIncasso($prenotazione, $evento, $dati, Prenotazione::STATO_CONFERMATA, $gateway, $transactionId);

            return $prenotazione;
        });

        $this->inviaNotifichePendenti();

        // Prima nota (f.13 piano "Gestione 2"): movimento automatico di
        // entrata per la prenotazione incassata — idempotente (unique su
        // origine) e best-effort: non altera mai l'esito del pagamento
        if ($risultato->pagata_at !== null) {
            app(PrimaNotaService::class)
                ->registraIncassoPrenotazioneBestEffort($risultato);
        }

        return $risultato;
    }

    /**
     * Incasso di un acconto o di un saldo, dal gateway o registrato a mano.
     * Idempotente sulla singola riga: chi paga due volte lo stesso acconto non
     * salda la prenotazione, il secondo incasso va fra i pagamenti da verificare.
     */
    public function onPagamentoParzialeCompletato(string $pagamentoId, string $associazioneId, string $gateway, string $transactionId, ?string $pagataDaAccountId = null): ?Prenotazione
    {
        $eventoId = Prenotazione::allTenants()->where('associazione_id', $associazioneId)
            ->whereIn('id', PagamentoPrenotazione::allTenants()->whereKey($pagamentoId)->select('prenotazione_id'))->value('evento_id');
        if ($eventoId === null) {
            Log::warning('PrenotazioneService: acconto o saldo inesistente', ['pagamento_id' => $pagamentoId, 'associazione_id' => $associazioneId, 'gateway' => $gateway]);

            return null;
        }

        [$prenotazione, $pagamento] = DB::transaction(function () use ($eventoId, $pagamentoId, $gateway, $transactionId, $pagataDaAccountId): array {
            // Ordine di lock unico: evento, prenotazione, pagamento
            $evento = $this->lockEvento($eventoId);
            $pagamento = PagamentoPrenotazione::allTenants()->findOrFail($pagamentoId);
            $prenotazione = Prenotazione::allTenants()->lockForUpdate()->findOrFail($pagamento->prenotazione_id);
            $pagamento = PagamentoPrenotazione::allTenants()->lockForUpdate()->findOrFail($pagamentoId);

            if ($pagamento->pagato_at !== null) {
                if ($pagamento->gateway_transaction_id !== $transactionId) {
                    Log::warning('PrenotazioneService: secondo incasso dello stesso acconto o saldo, da rimborsare a mano', ['pagamento_id' => $pagamentoId, 'gateway' => $gateway, 'transaction_id' => $transactionId]);
                    $this->daVerificare($prenotazione, (float) $pagamento->importo, $gateway, $transactionId,
                        PagamentoDaVerificare::DI_PRENOTAZIONE." {$pagamento->tipo} della prenotazione {$prenotazione->codice}, evento {$evento->titolo}");
                }

                return [$prenotazione, $pagamento];
            }
            if ($this->incassoSenzaPosto($prenotazione, $evento, (float) $pagamento->importo, $gateway, $transactionId)) {
                return [$prenotazione, $pagamento];
            }

            $pagamento->forceFill(['gateway' => $gateway, 'gateway_transaction_id' => $transactionId, 'pagato_at' => now()])->save();
            $saldata = $prenotazione->pagamenti()->withoutGlobalScopes()->whereNull('pagato_at')->doesntExist();
            $dati = ['gateway' => $gateway, 'gateway_transaction_id' => $transactionId, 'pagata_da_account_id' => $pagataDaAccountId, 'scadenza_pagamento_at' => null]
                + ($saldata ? ['pagata_at' => now()] : []);
            $this->applicaIncasso($prenotazione, $evento, $dati, $saldata ? Prenotazione::STATO_CONFERMATA : Prenotazione::STATO_ACCONTO_PAGATO, $gateway, $transactionId);

            return [$prenotazione, $pagamento];
        });

        $this->inviaNotifichePendenti();
        app(PrimaNotaService::class)->registraPagamentoPrenotazioneBestEffort($pagamento);

        return $prenotazione;
    }

    /**
     * Denaro arrivato su una prenotazione scaduta che non si può riconfermare:
     * i posti sono andati ad altri, oppure la stessa persona ha già prenotato
     * di nuovo. La prenotazione resta scaduta e l'incasso va fra i pagamenti da
     * verificare, dove la segreteria decide se restituirlo. Se a registrarlo è
     * la segreteria glielo si dice subito e non si registra nulla. Sotto i lock
     * di chi chiama.
     */
    private function incassoSenzaPosto(Prenotazione $prenotazione, Evento $evento, float $importo, string $gateway, string $transactionId): bool
    {
        // Lo stesso avviso ripetuto: anche se nel frattempo un posto si è liberato, quel denaro può essere già tornato indietro
        if (PagamentoDaVerificare::query()->withoutGlobalScopes()->where('gateway', $gateway)->where('transaction_id', $transactionId)->exists()) {
            return true;
        }
        if ($prenotazione->stato !== Prenotazione::STATO_SCADUTA || $evento->trashed() || $evento->isAnnullato()) {
            return false;
        }
        $altre = $this->altrePrenotazioni($prenotazione);
        $rifatta = $altre->isNotEmpty();
        if (! $rifatta && ($evento->capienza === null || Prenotazione::postiOccupati($evento->id) + $prenotazione->posti <= $evento->capienza)) {
            return false;
        }
        if ($gateway === 'offline') {
            throw match (true) {
                ! $rifatta => PrenotazioneException::scadutaSenzaPosti(),
                // Una già pagata o in lista d'attesa non accetta un pagamento
                $altre->intersect([Prenotazione::STATO_IN_ATTESA_PAGAMENTO, Prenotazione::STATO_ACCONTO_PAGATO])->isNotEmpty() => PrenotazioneException::scadutaERifatta(),
                default => PrenotazioneException::scadutaConUnAltra(),
            };
        }

        Log::warning('PrenotazioneService: pagamento arrivato dopo la scadenza e non riconfermabile, da verificare', [
            'prenotazione_id' => $prenotazione->id, 'evento_id' => $evento->id, 'gateway' => $gateway, 'transaction_id' => $transactionId,
        ]);
        $this->daVerificare($prenotazione, $importo, $gateway, $transactionId, PagamentoDaVerificare::IN_RITARDO
            ." prenotazione {$prenotazione->codice}, evento {$evento->titolo}. ".($rifatta ? 'Nel frattempo ha prenotato di nuovo.' : 'I posti erano già andati ad altri.'));
        $this->accodaNotifica('notificaPagamentoInRitardo', $prenotazione);

        return true;
    }

    /**
     * Gli stati delle altre prenotazioni della stessa persona per lo stesso
     * evento, attive o in lista d'attesa.
     *
     * @return Collection<int, string>
     */
    private function altrePrenotazioni(Prenotazione $prenotazione): Collection
    {
        $socioId = $prenotazione->socio_tutelato_id ?? $prenotazione->account()->withoutGlobalScopes()->value('socio_id');
        $socio = $socioId === null ? null : Socio::query()->withoutGlobalScopes()->find($socioId);

        return Prenotazione::query()->withoutGlobalScopes()->where('evento_id', $prenotazione->evento_id)->whereKeyNot($prenotazione->id)
            ->when($socio,
                fn ($query, $socio) => $query->delSocio($socio),
                fn ($query) => $query->where('account_id', $prenotazione->account_id)->whereNull('socio_tutelato_id'))
            ->whereIn('stato', [...Prenotazione::STATI_ATTIVI, Prenotazione::STATO_LISTA_ATTESA])
            ->toBase()->pluck('stato');
    }

    private function daVerificare(Prenotazione $prenotazione, float $importo, string $gateway, string $transactionId, string $nota): void
    {
        PagamentoDaVerificare::query()->withoutGlobalScopes()->firstOrCreate(['gateway' => $gateway, 'transaction_id' => $transactionId], [
            'associazione_id' => $prenotazione->associazione_id,
            'socio_id' => $prenotazione->socio_tutelato_id ?? $prenotazione->account()->withoutGlobalScopes()->value('socio_id'),
            'importo' => $importo,
            'ricevuto_il' => now(),
            'stato' => PagamentoDaVerificare::STATO_DA_VERIFICARE,
            'nota' => $nota,
        ]);
    }

    /**
     * Stato della prenotazione dopo un incasso, sotto i lock di chi chiama.
     *
     * @param  array<string, mixed>  $dati
     */
    private function applicaIncasso(Prenotazione $prenotazione, Evento $evento, array $dati, string $statoPagato, string $gateway, string $transactionId): void
    {
        $confermabile = in_array($prenotazione->stato, [
            Prenotazione::STATO_IN_ATTESA_PAGAMENTO,
            Prenotazione::STATO_ACCONTO_PAGATO,
            Prenotazione::STATO_SCADUTA, // i posti ci sono ancora: incassoSenzaPosto() l'ha già guardato
        ], true);

        $nonSiFa = $evento->trashed() || $evento->isAnnullato();
        $motivoTardivo = $evento->trashed()
            ? "Pagamento ricevuto dopo l'eliminazione dell'evento: rimborso da gestire manualmente"
            : "Pagamento ricevuto dopo l'annullamento dell'evento: rimborso da fare";

        if ($confermabile && $nonSiFa) {
            // Pagamento tardivo (checkout ancora aperto) su un evento che non
            // si fa: nessuna riconferma per una data che non esiste più.
            // L'incasso resta registrato, la prenotazione annullata con il
            // motivo; il rimborso è manuale (nessun rimborso automatico)
            $dati['stato'] = Prenotazione::STATO_ANNULLATA;
            $dati['annullata_at'] = $prenotazione->annullata_at ?? now();
            $dati['motivo_annullamento'] = $motivoTardivo;
            $this->accodaNotifica('notificaAnnullata', $prenotazione);

            Log::warning('PrenotazioneService: pagamento su prenotazione di un evento eliminato o annullato, rimborso da gestire', [
                'prenotazione_id' => $prenotazione->id,
                'evento_id' => $evento->id,
                'stato' => $prenotazione->stato,
                'gateway' => $gateway,
                'transaction_id' => $transactionId,
            ]);
        } elseif ($confermabile) {
            $dati['stato'] = $statoPagato;
            $this->accodaNotifica($statoPagato === Prenotazione::STATO_ACCONTO_PAGATO ? 'notificaAccontoPagato' : 'notificaConfermata', $prenotazione);
        } elseif ($prenotazione->stato === Prenotazione::STATO_ANNULLATA && $nonSiFa) {
            // Prenotazione in attesa annullata insieme all'evento e poi pagata
            // dal checkout ancora aperto: stesso esito del ramo sopra (motivo
            // esplicito e nuovo avviso, che ora cita il rimborso perché la
            // prenotazione risulta pagata)
            $dati['motivo_annullamento'] = $motivoTardivo;
            $this->accodaNotifica('notificaAnnullata', $prenotazione);

            Log::warning('PrenotazioneService: pagamento su prenotazione di un evento eliminato o annullato, rimborso da gestire', [
                'prenotazione_id' => $prenotazione->id,
                'evento_id' => $evento->id,
                'stato' => $prenotazione->stato,
                'gateway' => $gateway,
                'transaction_id' => $transactionId,
            ]);
        } else {
            // Stato inatteso (es. annullata): registra l'incasso senza
            // cambiare stato, il follow-up (rimborso manuale) è in admin
            Log::warning('PrenotazioneService: pagamento su prenotazione non confermabile', [
                'prenotazione_id' => $prenotazione->id,
                'stato' => $prenotazione->stato,
                'gateway' => $gateway,
                'transaction_id' => $transactionId,
            ]);
        }

        $prenotazione->forceFill($dati)->save();
        if ($nonSiFa || $prenotazione->rinvio_risposta === Prenotazione::RINVIO_RINUNCIA) {
            app(RimborsiPrenotazioni::class)->prepara($prenotazione, 'Pagamento arrivato dopo l\'annullamento');
        }
    }

    /**
     * Acconto e saldo di una prenotazione appena messa in attesa di pagamento.
     * Sotto un euro per parte non si divide: si paga tutto insieme.
     */
    private function dividiPagamento(Prenotazione $prenotazione, Evento $evento): void
    {
        $entro = $evento->saldoEntro();
        if ($entro === null || $prenotazione->stato !== Prenotazione::STATO_IN_ATTESA_PAGAMENTO) {
            return;
        }
        $acconto = round((float) $prenotazione->importo_totale * $evento->acconto_percentuale / 100, 2);
        $saldo = round((float) $prenotazione->importo_totale - $acconto, 2);
        if ($acconto < 1 || $saldo < 1) {
            return;
        }
        foreach ([PagamentoPrenotazione::ACCONTO => [$acconto, null], PagamentoPrenotazione::SALDO => [$saldo, $entro]] as $tipo => [$importo, $data]) {
            $prenotazione->pagamenti()->create([
                'associazione_id' => $prenotazione->associazione_id,
                'tipo' => $tipo,
                'importo' => $importo,
                'entro' => $data,
                'rimborsabile' => $evento->acconto_rimborsabile,
            ]);
        }
    }

    /**
     * Ricorda i saldi da pagare: una volta nella settimana prima della data e
     * una volta dopo. Nessuna prenotazione si annulla da sola: con un acconto
     * già versato decide l'associazione.
     */
    public function inviaPromemoriaSaldi(): int
    {
        $inviati = 0;
        PagamentoPrenotazione::allTenants()->where('tipo', PagamentoPrenotazione::SALDO)->whereNull('pagato_at')
            ->whereDate('entro', '<=', OraItaliana::giorno()->addDays(self::GIORNI_PROMEMORIA_SALDO))
            ->where(fn ($q) => $q->whereNull('sollecitato_il')
                ->orWhere(fn ($q) => $q->whereDate('entro', '<', OraItaliana::giorno())->whereColumn('sollecitato_il', '<=', 'entro')))
            ->whereHas('prenotazione', fn ($q) => $q->withoutGlobalScopes()->where('stato', Prenotazione::STATO_ACCONTO_PAGATO)
                ->whereHas('evento', fn ($q) => $q->withoutGlobalScopes()->whereNull('deleted_at')->whereNull('annullato_at')->where('data_evento', '>', OraItaliana::adesso())))
            ->with(['prenotazione' => fn ($q) => $q->withoutGlobalScopes()])
            ->orderBy('id')->get()
            ->each(function (PagamentoPrenotazione $saldo) use (&$inviati): void {
                // Segnato prima dell'invio: due esecuzioni insieme non avvisano due volte
                $segnato = PagamentoPrenotazione::allTenants()->whereKey($saldo->id)->whereNull('pagato_at')
                    ->where(fn ($q) => $saldo->sollecitato_il === null ? $q->whereNull('sollecitato_il') : $q->whereDate('sollecitato_il', $saldo->sollecitato_il))
                    ->update(['sollecitato_il' => OraItaliana::oggi()->toDateString()]);
                if ($segnato === 1 && $saldo->prenotazione !== null) {
                    $this->notificaAccount($saldo->prenotazione, new SaldoDaPagareNotification($saldo->prenotazione, $saldo));
                    $inviati++;
                }
            });

        return $inviati;
    }

    // ------------------------------------------------------------------
    // Promemoria eventi (scheduler, giornaliero)
    // ------------------------------------------------------------------

    /**
     * Invia il promemoria alle prenotazioni CONFERMATE di eventi che
     * iniziano tra 24h e 48h, se l'account ha la preferenza attiva
     * (default: attiva). La finestra di 24h con esecuzione giornaliera
     * garantisce un solo promemoria per prenotazione.
     *
     * Ritorna il numero di promemoria inviati.
     */
    public function inviaPromemoriaEventi(): int
    {
        $eventoIds = Evento::allTenants()->nonAnnullati()
            ->whereBetween('data_evento', [
                OraItaliana::adesso()->addHours(self::ORE_PROMEMORIA_MIN),
                OraItaliana::adesso()->addHours(self::ORE_PROMEMORIA_MAX),
            ])
            ->pluck('id');

        if ($eventoIds->isEmpty()) {
            return 0;
        }

        $inviati = 0;

        Prenotazione::allTenants()
            ->whereIn('evento_id', $eventoIds)
            ->where('stato', Prenotazione::STATO_CONFERMATA)
            ->with(['account' => fn ($q) => $q->withoutGlobalScope('associazione')])
            ->orderBy('created_at')
            ->get()
            ->each(function (Prenotazione $prenotazione) use (&$inviati): void {
                $account = $prenotazione->account;

                if ($prenotazione->account_id === null) {
                    if (DestinatarioPrenotazione::di($prenotazione) === null) {
                        return;
                    }
                } elseif ($account === null || ! $account->attivo
                || ($prenotazione->socio_tutelato_id !== null
                    && (! $account->hasVerifiedEmail() || ! app(PrenotazionePolicy::class)->view($account, $prenotazione)))) {
                    return;
                }

                // Preferenza promemoria: attiva se non esplicitamente disattivata
                if (($account->preferenze['promemoria_eventi'] ?? true) === false) {
                    return;
                }

                $this->notificaPromemoriaEvento($prenotazione);
                $inviati++;
            });

        return $inviati;
    }

    // ------------------------------------------------------------------
    // Helper interni (lock, conteggi, codici)
    // ------------------------------------------------------------------

    /**
     * Mutex per-evento: SELECT ... FOR UPDATE sulla riga eventi.
     * Va chiamato come PRIMA acquisizione dentro la transazione.
     * Pubblico perché lo condivide la modifica della capienza
     * (CapienzaEventoService, SerieEventiService): stesso mutex.
     */
    public function lockEvento(string $eventoId): Evento
    {
        return Evento::query()
            ->withoutGlobalScopes()
            ->whereKey($eventoId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    /**
     * Posti occupati DENTRO il lock: SUM(posti) sulle prenotazioni attive.
     */
    protected function postiOccupatiLocked(Evento $evento): int
    {
        return Prenotazione::postiOccupati($evento->id);
    }

    /**
     * Posti disponibili DENTRO il lock (null = capienza illimitata).
     */
    protected function postiDisponibiliLocked(Evento $evento): ?int
    {
        if ($evento->capienza === null) {
            return null;
        }

        return max(0, (int) $evento->capienza - $this->postiOccupatiLocked($evento));
    }

    /**
     * Codice prenotazione PRN-XXXXXX univoco per tenant (collisioni
     * rarissime su base32^6, ma il retry costa nulla).
     */
    protected function generaCodiceUnivoco(string $associazioneId): string
    {
        do {
            $codice = Prenotazione::generaCodice();

            $esiste = Prenotazione::allTenants()
                ->where('associazione_id', $associazioneId)
                ->where('codice', $codice)
                ->exists();
        } while ($esiste);

        return $codice;
    }

    // ------------------------------------------------------------------
    // Notifiche: accodate in transazione, inviate dopo il commit
    // ------------------------------------------------------------------

    protected function accodaNotifica(string $metodo, Prenotazione $prenotazione): void
    {
        $this->notifichePendenti[] = [$metodo, $prenotazione];
    }

    /**
     * Smaltisce le notifiche accodate. Chiamato dai metodi pubblici DOPO
     * il commit della transazione: un fallimento di invio non fa mai
     * rollback dei posti.
     *
     * Se il metodo pubblico gira a sua volta dentro una transazione più
     * esterna (per esempio la riparazione di integrità, che promuove le liste
     * d'attesa di più eventi in un'unica transazione), l'invio aspetta il
     * commit di quella: se torna indietro, le notifiche vengono scartate e
     * nessuno riceve l'avviso di una promozione annullata.
     */
    protected function inviaNotifichePendenti(): void
    {
        $pendenti = $this->notifichePendenti;
        $this->notifichePendenti = [];

        if ($pendenti === []) {
            return;
        }

        DB::afterCommit(fn () => $this->invia($pendenti));
    }

    /**
     * @param  list<array{0: string, 1: Prenotazione}>  $pendenti
     */
    private function invia(array $pendenti): void
    {
        foreach ($pendenti as [$metodo, $prenotazione]) {
            try {
                $this->{$metodo}($prenotazione);
            } catch (\Throwable $e) {
                Log::error("PrenotazioneService: invio notifica {$metodo} fallito", [
                    'prenotazione_id' => $prenotazione->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /*
    |----------------------------------------------------------------------
    | Hook notifiche (App\Notifications\Prenotazioni\*, pattern
    | PagamentoQuotaNotification: ShouldQueue, database+mail per tenant).
    | Invocati SEMPRE fuori dalla transazione di dominio, best-effort:
    | un fallimento viene loggato senza propagarsi (inviaNotifichePendenti
    | e notificaAccount fanno entrambi da rete di protezione).
    |----------------------------------------------------------------------
    */

    protected function notificaConfermata(Prenotazione $prenotazione): void
    {
        $this->notificaAccount($prenotazione, new ConfermataNotification($prenotazione));
    }

    protected function notificaAccontoPagato(Prenotazione $prenotazione): void
    {
        $saldo = $prenotazione->pagamentoDovuto();
        if ($saldo !== null) {
            $this->notificaAccount($prenotazione, new AccontoPagatoNotification($prenotazione, $saldo));
        }
    }

    protected function notificaInAttesaPagamento(Prenotazione $prenotazione): void
    {
        $this->notificaAccount($prenotazione, new InAttesaPagamentoNotification($prenotazione));
    }

    protected function notificaInListaAttesa(Prenotazione $prenotazione): void
    {
        $this->notificaAccount($prenotazione, new InListaAttesaNotification($prenotazione));
    }

    protected function notificaPromozioneListaAttesa(Prenotazione $prenotazione): void
    {
        $this->notificaAccount($prenotazione, new PromozioneListaAttesaNotification($prenotazione));
    }

    protected function notificaPagamentoScaduto(Prenotazione $prenotazione): void
    {
        $this->notificaAccount($prenotazione, new PagamentoScadutoNotification($prenotazione));
    }

    protected function notificaPagamentoInRitardo(Prenotazione $prenotazione): void
    {
        $this->notificaAccount($prenotazione, new PagamentoInRitardoNotification($prenotazione));
    }

    protected function notificaAnnullata(Prenotazione $prenotazione): void
    {
        $this->notificaAccount($prenotazione, new AnnullataNotification($prenotazione));
    }

    protected function notificaRinviata(Prenotazione $prenotazione): void
    {
        $this->notificaAccount($prenotazione, new EventoRinviatoNotification($prenotazione));
    }

    protected function notificaInApprovazione(Prenotazione $prenotazione): void
    {
        $this->notificaAccount($prenotazione, new InApprovazioneNotification($prenotazione));
    }

    protected function notificaRifiutata(Prenotazione $prenotazione): void
    {
        $this->notificaAccount($prenotazione, new RifiutataNotification($prenotazione));
    }

    /**
     * Richiesta in approvazione: avviso agli amministratori attivi del
     * tenant (stesso destinatario di notificaEventoEsaurito). Best-effort,
     * fuori dalla transazione.
     */
    protected function notificaDaApprovare(Prenotazione $prenotazione): void
    {
        try {
            $admins = Utente::query()
                ->where('associazione_id', $prenotazione->associazione_id)
                ->where('ruolo', Utente::RUOLO_ADMIN_ASSOCIAZIONE)
                ->where('attivo', true)
                ->get();

            if ($admins->isNotEmpty()) {
                Notification::send($admins, new DaApprovareNotification($prenotazione));
            }
        } catch (\Throwable $e) {
            Log::error('PrenotazioneService: notifica prenotazione da approvare fallita', [
                'prenotazione_id' => $prenotazione->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    protected function notificaPromemoriaEvento(Prenotazione $prenotazione): void
    {
        $this->notificaAccount($prenotazione, new PromemoriaEventoNotification($prenotazione));
    }

    /**
     * Evento al completo: avviso agli amministratori attivi del tenant
     * (ruolo admin_associazione). Best-effort, fuori dalla transazione.
     */
    protected function notificaEventoEsaurito(Prenotazione $prenotazione): void
    {
        try {
            $evento = Evento::query()
                ->withoutGlobalScopes()
                ->find($prenotazione->evento_id);

            if ($evento === null) {
                return;
            }

            $admins = Utente::query()
                ->where('associazione_id', $evento->associazione_id)
                ->where('ruolo', Utente::RUOLO_ADMIN_ASSOCIAZIONE)
                ->where('attivo', true)
                ->get();

            if ($admins->isNotEmpty()) {
                Notification::send($admins, new EventoEsauritoNotification($evento));
            }
        } catch (\Throwable $e) {
            Log::error('PrenotazioneService: notifica evento esaurito fallita', [
                'evento_id' => $prenotazione->evento_id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Invio best-effort a chi ha prenotato (DestinatarioPrenotazione). Gli
     * account disattivati o anonimizzati non ricevono nulla.
     */
    protected function notificaAccount(Prenotazione $prenotazione, NotificationMessage $notifica): void
    {
        try {
            DestinatarioPrenotazione::di($prenotazione)?->notify($notifica);
        } catch (\Throwable $e) {
            Log::error('PrenotazioneService: invio notifica account fallito', [
                'prenotazione_id' => $prenotazione->id,
                'notifica' => $notifica::class,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
