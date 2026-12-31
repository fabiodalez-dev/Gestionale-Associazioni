<?php

namespace App\Services\Email;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\Convocazione;
use App\Models\Evento;
use App\Models\IscrizioneCorso;
use App\Models\PagamentoPrenotazione;
use App\Models\Prenotazione;
use App\Models\PrenotazioneSpazio;
use App\Models\Quota;
use App\Models\Ricevuta;
use App\Models\RichiestaIscrizione;
use App\Models\Scadenza;
use App\Models\Socio;
use App\Models\Utente;
use App\Notifications\Accounts\BenvenutoAccount;
use App\Notifications\Accounts\ResetPasswordAccount;
use App\Notifications\Accounts\RichiestaSocioRicevuta;
use App\Notifications\Accounts\VerificaEmailAccount;
use App\Notifications\Asd\ConvocazioneNotification;
use App\Notifications\Asd\IscrizioneCorsoNotification;
use App\Notifications\Economia\FascicoloNotification;
use App\Notifications\Iscrizioni\ConfermaRichiestaInviataNotification;
use App\Notifications\Iscrizioni\IscrizioneApprovataNotification;
use App\Notifications\Iscrizioni\IscrizioneRifiutataNotification;
use App\Notifications\Iscrizioni\RichiestaIscrizioneRicevutaNotification;
use App\Notifications\Operativita\RiepilogoSettimanaleNotification;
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
use App\Notifications\PromemoriaScadenzaNotification;
use App\Notifications\Quote\BenvenutoSocioNotification;
use App\Notifications\Quote\PagamentoQuotaNotification;
use App\Notifications\Quote\RicevutaQuotaNotification;
use App\Notifications\SpaziRisorse\ControlliInScadenzaNotification;
use App\Notifications\SpaziRisorse\PrenotazioneSpazioNotification;
use App\Notifications\Struttura\AccessoInScadenzaNotification;
use App\Notifications\Struttura\EsportazioneNotification;
use App\Notifications\VolontariTurni\AbilitazioneInScadenzaNotification;
use App\Notifications\VolontariTurni\AbilitazioniInScadenzaNotification;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Centro anteprime email (f.20 PIANO-VITA-SOCIALE): catalogo delle
 * notifiche di sistema con anteprima HTML renderizzata su DATI DI ESEMPIO
 * (modelli in memoria, mai persistiti) e payload per l'invio di prova.
 *
 * Il rendering passa da MailMessage::render(): le notifiche brandizzate
 * (TenantNotificationMailer::brandizza) mostrano il layout emails.layout
 * con logo/nome/colore del tenant corrente.
 */
class EmailAnteprimaService
{
    /**
     * Catalogo delle notifiche disponibili in anteprima.
     *
     * @return array<string, array{nome: string, categoria: string, descrizione: string}>
     */
    public function catalogo(): array
    {
        return [
            // --- Iscrizioni & conferme -----------------------------------
            'conferma_richiesta_iscrizione' => [
                'nome' => 'Conferma richiesta ricevuta',
                'categoria' => 'Iscrizioni',
                'descrizione' => 'Al richiedente subito dopo l\'invio del form pubblico, con il riepilogo dei dati.',
            ],
            'iscrizione_approvata' => [
                'nome' => 'Benvenuto socio (approvazione)',
                'categoria' => 'Iscrizioni',
                'descrizione' => 'All\'account quando la richiesta è approvata, con tessera in allegato se generata.',
            ],
            'iscrizione_rifiutata' => [
                'nome' => 'Richiesta non approvata',
                'categoria' => 'Iscrizioni',
                'descrizione' => 'All\'account quando la richiesta viene rifiutata, con il motivo.',
            ],
            'richiesta_iscrizione_admin' => [
                'nome' => 'Nuova richiesta (agli admin)',
                'categoria' => 'Iscrizioni',
                'descrizione' => 'Agli amministratori quando arriva una richiesta dal form pubblico.',
            ],
            'richiesta_socio_admin' => [
                'nome' => 'Richiesta "diventa socio" (agli admin)',
                'categoria' => 'Iscrizioni',
                'descrizione' => 'Agli amministratori quando un account chiede di diventare socio.',
            ],

            // --- Quote & ricevute ----------------------------------------
            'pagamento_quota' => [
                'nome' => 'Conferma pagamento quota',
                'categoria' => 'Quote e ricevute',
                'descrizione' => 'Al socio quando il pagamento della quota viene registrato.',
            ],
            'ricevuta_quota' => [
                'nome' => 'Ricevuta quota (PDF)',
                'categoria' => 'Quote e ricevute',
                'descrizione' => 'Al socio con la ricevuta numerata per anno in allegato.',
            ],
            'benvenuto_socio' => [
                'nome' => 'Benvenuto socio (pagamento online)',
                'categoria' => 'Quote e ricevute',
                'descrizione' => 'Al socio attivato automaticamente dopo il pagamento online.',
            ],

            'iscrizione_corso' => [
                'nome' => 'Iscrizione a un corso',
                'categoria' => 'Iscrizioni',
                'descrizione' => 'Al socio (o al tutore) che si è iscritto online a un corso, a ogni passaggio.',
            ],

            // --- Prenotazioni & eventi ------------------------------------
            'esportazione_chiesta' => [
                'nome' => 'Archivio dei dati chiesto',
                'categoria' => 'Account',
                'descrizione' => 'Agli altri amministratori quando qualcuno chiede l\'archivio completo dei dati.',
            ],
            'esportazione_pronta' => [
                'nome' => 'Archivio dei dati pronto',
                'categoria' => 'Account',
                'descrizione' => 'A chi ha chiesto l\'archivio completo, quando si può scaricare.',
            ],
            'esportazione_errore' => [
                'nome' => 'Archivio dei dati non riuscito',
                'categoria' => 'Account',
                'descrizione' => 'A chi ha chiesto l\'archivio completo, se la preparazione si ferma.',
            ],
            'fascicolo_pronto' => [
                'nome' => 'Fascicolo dell\'esercizio pronto',
                'categoria' => 'Account',
                'descrizione' => 'A chi ha chiesto il fascicolo contabile, quando si può scaricare.',
            ],
            'fascicolo_errore' => [
                'nome' => 'Fascicolo dell\'esercizio non riuscito',
                'categoria' => 'Account',
                'descrizione' => 'A chi ha chiesto il fascicolo contabile, se la preparazione si ferma.',
            ],
            'accesso_in_scadenza' => [
                'nome' => 'Accesso in scadenza',
                'categoria' => 'Account',
                'descrizione' => 'Agli amministratori, una settimana prima che finisca l\'accesso di una persona dello staff.',
            ],
            'abilitazione_in_scadenza' => [
                'nome' => 'Abilitazione in scadenza',
                'categoria' => 'Promemoria',
                'descrizione' => 'Alla persona, 60 e 30 giorni prima che scada un\'abilitazione.',
            ],
            'abilitazioni_riepilogo' => [
                'nome' => 'Abilitazioni in scadenza (amministratori)',
                'categoria' => 'Promemoria',
                'descrizione' => 'Agli amministratori, con tutte le abilitazioni che stanno per scadere.',
            ],
            'controlli_attrezzature' => [
                'nome' => 'Controlli di mezzi e attrezzature',
                'categoria' => 'Promemoria',
                'descrizione' => 'Agli amministratori, i giorni prima scelti per ogni controllo.',
            ],
            'convocazione_gara' => [
                'nome' => 'Convocazione a una gara',
                'categoria' => 'Prenotazioni',
                'descrizione' => 'All\'atleta convocato, e al tutore se è minorenne: convocazione, cambi, promemoria.',
            ],
            'prenotazione_spazio' => [
                'nome' => 'Prenotazione di uno spazio',
                'categoria' => 'Prenotazioni',
                'descrizione' => 'Al socio che ha prenotato una sala o un campo, a ogni passaggio.',
            ],
            'prenotazione_confermata' => [
                'nome' => 'Prenotazione confermata',
                'categoria' => 'Prenotazioni',
                'descrizione' => 'All\'account con il biglietto in allegato.',
            ],
            'prenotazione_in_approvazione' => [
                'nome' => 'Prenotazione in approvazione',
                'categoria' => 'Prenotazioni',
                'descrizione' => 'All\'account quando l\'evento richiede approvazione manuale.',
            ],
            'prenotazione_in_attesa_pagamento' => [
                'nome' => 'Prenotazione in attesa di pagamento',
                'categoria' => 'Prenotazioni',
                'descrizione' => 'All\'account con importo e scadenza del pagamento.',
            ],
            'prenotazione_in_lista_attesa' => [
                'nome' => 'Prenotazione in lista d\'attesa',
                'categoria' => 'Prenotazioni',
                'descrizione' => 'All\'account quando l\'evento è al completo.',
            ],
            'prenotazione_promossa' => [
                'nome' => 'Promozione dalla lista d\'attesa',
                'categoria' => 'Prenotazioni',
                'descrizione' => 'All\'account quando si liberano posti.',
            ],
            'prenotazione_promemoria' => [
                'nome' => 'Promemoria evento (domani)',
                'categoria' => 'Prenotazioni',
                'descrizione' => 'All\'account il giorno prima dell\'evento.',
            ],
            'prenotazione_acconto' => [
                'nome' => 'Acconto ricevuto',
                'categoria' => 'Prenotazioni',
                'descrizione' => 'All\'account quando paga l\'acconto di un evento.',
            ],
            'prenotazione_saldo' => [
                'nome' => 'Saldo da pagare',
                'categoria' => 'Prenotazioni',
                'descrizione' => 'All\'account prima della data del saldo e quando è passata.',
            ],
            'prenotazione_annullata' => [
                'nome' => 'Prenotazione annullata',
                'categoria' => 'Prenotazioni',
                'descrizione' => 'All\'account quando la prenotazione viene annullata.',
            ],
            'prenotazione_evento_rinviato' => [
                'nome' => 'Evento rinviato',
                'categoria' => 'Prenotazioni',
                'descrizione' => 'All\'account che ha prenotato, con il link per confermare o rinunciare.',
            ],
            'prenotazione_rifiutata' => [
                'nome' => 'Prenotazione rifiutata',
                'categoria' => 'Prenotazioni',
                'descrizione' => 'All\'account quando l\'admin rifiuta la prenotazione.',
            ],
            'prenotazione_pagamento_scaduto' => [
                'nome' => 'Pagamento prenotazione scaduto',
                'categoria' => 'Prenotazioni',
                'descrizione' => 'All\'account quando il termine di pagamento è superato.',
            ],
            'prenotazione_pagamento_in_ritardo' => [
                'nome' => 'Pagamento arrivato in ritardo',
                'categoria' => 'Prenotazioni',
                'descrizione' => 'All\'account quando il pagamento arriva dopo la scadenza e i posti non ci sono più.',
            ],
            'prenotazione_da_approvare_admin' => [
                'nome' => 'Prenotazione da approvare (agli admin)',
                'categoria' => 'Prenotazioni',
                'descrizione' => 'Agli amministratori per ogni prenotazione da approvare.',
            ],
            'evento_esaurito_admin' => [
                'nome' => 'Evento al completo (agli admin)',
                'categoria' => 'Prenotazioni',
                'descrizione' => 'Agli amministratori quando l\'evento raggiunge la capienza.',
            ],

            // --- Account frontend pubblico ---------------------------------
            'benvenuto_account' => [
                'nome' => 'Benvenuto account',
                'categoria' => 'Account',
                'descrizione' => 'All\'account dopo la verifica dell\'email.',
            ],
            'verifica_email_account' => [
                'nome' => 'Verifica email account',
                'categoria' => 'Account',
                'descrizione' => 'Link firmato di verifica dopo la registrazione.',
            ],
            'reset_password_account' => [
                'nome' => 'Reset password account',
                'categoria' => 'Account',
                'descrizione' => 'Link di reimpostazione password.',
            ],

            // --- Promemoria interni ----------------------------------------
            'promemoria_scadenza' => [
                'nome' => 'Promemoria scadenza interna',
                'categoria' => 'Promemoria',
                'descrizione' => 'All\'assegnatario (o agli admin) per le scadenze in finestra promemoria.',
            ],
            'riepilogo_settimanale' => [
                'nome' => 'Riepilogo settimanale',
                'categoria' => 'Promemoria',
                'descrizione' => 'A chi lo accende dal profilo, con i numeri che può vedere.',
            ],
        ];
    }

    /**
     * Anteprima della notifica su dati di esempio.
     *
     * @return array{subject: string, html: string}
     *
     * @throws InvalidArgumentException codice non in catalogo
     */
    public function anteprima(string $codice, Associazione $associazione): array
    {
        $mail = $this->mailMessage($codice, $associazione);

        return [
            'subject' => $mail->subject !== null && $mail->subject !== '' ? $mail->subject : 'Notifica',
            'html' => (string) $mail->render(),
        ];
    }

    /**
     * MailMessage della notifica costruita su dati di esempio.
     *
     * @throws InvalidArgumentException codice non in catalogo
     */
    public function mailMessage(string $codice, Associazione $associazione): MailMessage
    {
        [$notifica, $notifiable] = $this->campione($codice, $associazione);

        if (! method_exists($notifica, 'toMail')) {
            throw new InvalidArgumentException("La notifica {$codice} non supporta il canale mail.");
        }

        $mail = $notifica->toMail($notifiable);

        if (! $mail instanceof MailMessage) {
            throw new InvalidArgumentException("La notifica {$codice} non produce una MailMessage.");
        }

        return $mail;
    }

    // ------------------------------------------------------------------
    // Campioni (modelli in memoria, MAI persistiti)
    // ------------------------------------------------------------------

    /**
     * @return array{0: Notification, 1: object}
     *
     * @throws InvalidArgumentException codice non in catalogo
     */
    protected function campione(string $codice, Associazione $associazione): array
    {
        $socio = $this->socioCampione($associazione);
        $account = $this->accountCampione($associazione);
        $admin = $this->adminCampione($associazione);

        return match ($codice) {
            'conferma_richiesta_iscrizione' => [
                new ConfermaRichiestaInviataNotification($this->richiestaCampione($associazione, $socio)),
                $account,
            ],
            'iscrizione_approvata' => [
                new IscrizioneApprovataNotification($this->richiestaCampione($associazione, $socio, RichiestaIscrizione::STATO_APPROVATA), '0042'),
                $account,
            ],
            'iscrizione_rifiutata' => [
                new IscrizioneRifiutataNotification($this->richiestaCampione($associazione, $socio, RichiestaIscrizione::STATO_RIFIUTATA)),
                $account,
            ],
            'richiesta_iscrizione_admin' => [
                new RichiestaIscrizioneRicevutaNotification($this->richiestaCampione($associazione, $socio)),
                $admin,
            ],
            'richiesta_socio_admin' => [
                new RichiestaSocioRicevuta($account, 'Vorrei partecipare alle attività dell\'associazione.'),
                $admin,
            ],
            'pagamento_quota' => [
                new PagamentoQuotaNotification($this->quotaCampione($associazione, $socio)),
                $socio,
            ],
            'ricevuta_quota' => [
                new RicevutaQuotaNotification($this->ricevutaCampione($associazione, $socio)),
                $socio,
            ],
            'benvenuto_socio' => [
                new BenvenutoSocioNotification($socio),
                $socio,
            ],
            'iscrizione_corso' => [
                new IscrizioneCorsoNotification($socio, 'Yoga per tutti', IscrizioneCorso::STATO_ATTIVA, today()->addDays(7)->format('d/m/Y')),
                $socio,
            ],
            'esportazione_chiesta' => [new EsportazioneNotification($associazione, 'chiesta', $admin->nome_completo), $admin],
            'esportazione_pronta' => [new EsportazioneNotification($associazione, 'pronta'), $admin],
            'esportazione_errore' => [new EsportazioneNotification($associazione, 'errore'), $admin],
            'fascicolo_pronto' => [new FascicoloNotification($associazione, 'pronta', (string) (now()->year - 1)), $admin],
            'fascicolo_errore' => [new FascicoloNotification($associazione, 'errore', (string) (now()->year - 1)), $admin],
            'accesso_in_scadenza' => [new AccessoInScadenzaNotification($associazione, $admin->nome_completo, today()->addDays(7)->format('d/m/Y')), $admin],
            'abilitazione_in_scadenza' => [new AbilitazioneInScadenzaNotification($associazione, $socio->nome, 'Primo soccorso', today()->addDays(30)->format('d/m/Y'), $socio), $socio],
            'abilitazioni_riepilogo' => [
                new AbilitazioniInScadenzaNotification($associazione, [['persona' => $socio->nome_completo, 'tipo' => 'Primo soccorso', 'scade' => today()->addDays(30)->format('d/m/Y')]]),
                $admin,
            ],
            'controlli_attrezzature' => [
                new ControlliInScadenzaNotification($associazione, [['bene' => 'Pulmino', 'tipo' => 'Revisione', 'data' => today()->addDays(30)->format('d/m/Y')]]),
                $admin,
            ],
            'convocazione_gara' => [
                new ConvocazioneNotification($socio, new Convocazione([
                    'titolo' => 'Trofeo di primavera', 'luogo' => 'Palestra comunale', 'inizio' => today()->addDays(7)->setTime(10, 0),
                    'ritrovo' => today()->addDays(7)->setTime(9, 0), 'rispondi_entro' => today()->addDays(4),
                ]), 'Under 14', ConvocazioneNotification::NUOVA, url('/area-soci')),
                $socio,
            ],
            'prenotazione_spazio' => [
                new PrenotazioneSpazioNotification($socio, 'Sala grande', today()->addDays(7)->format('d/m/Y').' 18:00–19:00', PrenotazioneSpazio::STATO_CONFERMATA, today()->addDay()->format('d/m/Y').' 12:00'),
                $socio,
            ],
            'prenotazione_confermata' => [
                new ConfermataNotification($this->prenotazioneCampione($associazione)),
                $account,
            ],
            'prenotazione_in_approvazione' => [
                new InApprovazioneNotification($this->prenotazioneCampione($associazione, Prenotazione::STATO_IN_APPROVAZIONE)),
                $account,
            ],
            'prenotazione_in_attesa_pagamento' => [
                new InAttesaPagamentoNotification($this->prenotazioneCampione($associazione, Prenotazione::STATO_IN_ATTESA_PAGAMENTO)),
                $account,
            ],
            'prenotazione_in_lista_attesa' => [
                new InListaAttesaNotification($this->prenotazioneCampione($associazione, Prenotazione::STATO_LISTA_ATTESA)),
                $account,
            ],
            'prenotazione_promossa' => [
                new PromozioneListaAttesaNotification($this->prenotazioneCampione($associazione, Prenotazione::STATO_IN_ATTESA_PAGAMENTO)),
                $account,
            ],
            'prenotazione_promemoria' => [
                new PromemoriaEventoNotification($this->prenotazioneCampione($associazione)),
                $account,
            ],
            'prenotazione_acconto' => [
                new AccontoPagatoNotification($this->prenotazioneCampione($associazione, Prenotazione::STATO_ACCONTO_PAGATO), $this->saldoCampione($associazione)),
                $account,
            ],
            'prenotazione_saldo' => [
                new SaldoDaPagareNotification($this->prenotazioneCampione($associazione, Prenotazione::STATO_ACCONTO_PAGATO), $this->saldoCampione($associazione)),
                $account,
            ],
            'prenotazione_annullata' => [
                new AnnullataNotification($this->prenotazioneCampione($associazione, Prenotazione::STATO_ANNULLATA, [
                    'motivo_annullamento' => 'Evento rinviato a data da destinarsi.',
                ])),
                $account,
            ],
            'prenotazione_evento_rinviato' => [
                new EventoRinviatoNotification($this->prenotazioneCampione($associazione)->setRelation('evento', $this->eventoCampione($associazione)->forceFill([
                    'rinviato_at' => now(), 'rinviato_dal' => now()->addDay()->setTime(18, 30), 'rinvio_entro' => now()->addDays(4), 'avviso_cambio' => 'È prevista pioggia tutto il giorno.',
                ]))),
                $account,
            ],
            'prenotazione_rifiutata' => [
                new RifiutataNotification($this->prenotazioneCampione($associazione, Prenotazione::STATO_ANNULLATA, [
                    'motivo_rifiuto' => 'Posti riservati ai soci.',
                ])),
                $account,
            ],
            'prenotazione_pagamento_scaduto' => [
                new PagamentoScadutoNotification($this->prenotazioneCampione($associazione, Prenotazione::STATO_SCADUTA)),
                $account,
            ],
            'prenotazione_pagamento_in_ritardo' => [
                new PagamentoInRitardoNotification($this->prenotazioneCampione($associazione, Prenotazione::STATO_SCADUTA)),
                $account,
            ],
            'prenotazione_da_approvare_admin' => [
                new DaApprovareNotification($this->prenotazioneCampione($associazione, Prenotazione::STATO_IN_APPROVAZIONE)),
                $admin,
            ],
            'evento_esaurito_admin' => [
                new EventoEsauritoNotification($this->eventoCampione($associazione)),
                $admin,
            ],
            'benvenuto_account' => [
                new BenvenutoAccount,
                $account,
            ],
            'verifica_email_account' => [
                new VerificaEmailAccount,
                $account,
            ],
            'reset_password_account' => [
                new ResetPasswordAccount(Str::random(64)),
                $account,
            ],
            'promemoria_scadenza' => [
                new PromemoriaScadenzaNotification($this->scadenzaCampione($associazione)),
                $admin,
            ],
            'riepilogo_settimanale' => [
                new RiepilogoSettimanaleNotification($associazione, [
                    ['titolo' => 'Domande di iscrizione', 'testo' => '3 in attesa. Per decidere sulla prima restano 12 giorni', 'url' => route('richieste-iscrizione.index')],
                    ['titolo' => 'Quote scadute e non pagate', 'testo' => '8, per € 240,00', 'url' => route('quote.index')],
                ]),
                $admin,
            ],
            default => throw new InvalidArgumentException("Notifica sconosciuta: {$codice}"),
        };
    }

    protected function socioCampione(Associazione $associazione): Socio
    {
        $socio = (new Socio)->forceFill([
            'id' => (string) Str::uuid(),
            'associazione_id' => $associazione->id,
            'numero_socio' => '0042',
            'nome' => 'Mario',
            'cognome' => 'Rossi',
            'email' => 'mario.rossi@example.com',
            'stato' => Socio::STATO_ATTIVO,
            'email_opt_out' => false,
        ]);
        $socio->setRelation('associazione', $associazione);

        return $socio;
    }

    protected function accountCampione(Associazione $associazione): Account
    {
        $account = (new Account)->forceFill([
            'id' => (string) Str::uuid(),
            'associazione_id' => $associazione->id,
            'nome' => 'Mario',
            'cognome' => 'Rossi',
            'email' => 'mario.rossi@example.com',
            'attivo' => true,
        ]);
        $account->setRelation('associazione', $associazione);

        return $account;
    }

    protected function adminCampione(Associazione $associazione): Utente
    {
        $admin = (new Utente)->forceFill([
            'id' => (string) Str::uuid(),
            'associazione_id' => $associazione->id,
            'nome' => 'Anna',
            'cognome' => 'Bianchi',
            'email' => 'admin@example.com',
        ]);
        $admin->setRelation('associazione', $associazione);

        return $admin;
    }

    protected function richiestaCampione(Associazione $associazione, Socio $socio, string $stato = RichiestaIscrizione::STATO_IN_ATTESA): RichiestaIscrizione
    {
        $richiesta = (new RichiestaIscrizione)->forceFill([
            'id' => (string) Str::uuid(),
            'associazione_id' => $associazione->id,
            'socio_id' => $socio->id,
            'stato' => $stato,
            'dati_form' => [
                'telefono' => '333 1234567',
                'codice_fiscale' => 'RSSMRA85T10A562S',
                'data_nascita' => '1985-12-10',
                'citta' => 'Milano',
            ],
            'motivo_rifiuto' => $stato === RichiestaIscrizione::STATO_RIFIUTATA
                ? 'Dati anagrafici incompleti.'
                : null,
        ]);
        $richiesta->setRelation('associazione', $associazione);
        $richiesta->setRelation('socio', $socio);

        return $richiesta;
    }

    protected function quotaCampione(Associazione $associazione, Socio $socio): Quota
    {
        $quota = (new Quota)->forceFill([
            'id' => (string) Str::uuid(),
            'associazione_id' => $associazione->id,
            'socio_id' => $socio->id,
            'anno' => (int) now()->year,
            'tipo' => 'Quota Associativa',
            'importo' => 50,
            'stato' => Quota::STATO_PAGATA,
            'data_pagamento' => now()->toDateString(),
            'metodo_pagamento' => 'stripe',
        ]);
        $quota->setRelation('associazione', $associazione);
        $quota->setRelation('socio', $socio);

        return $quota;
    }

    protected function ricevutaCampione(Associazione $associazione, Socio $socio): Ricevuta
    {
        $ricevuta = (new Ricevuta)->forceFill([
            'id' => (string) Str::uuid(),
            'associazione_id' => $associazione->id,
            'numero' => 12,
            'anno' => (int) now()->year,
            'importo' => 50,
            'emessa_at' => now(),
        ]);

        $quota = $this->quotaCampione($associazione, $socio);
        $ricevuta->forceFill(['quota_id' => $quota->id]);
        $ricevuta->setRelation('associazione', $associazione);
        $ricevuta->setRelation('quota', $quota);

        return $ricevuta;
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    protected function prenotazioneCampione(Associazione $associazione, string $stato = Prenotazione::STATO_CONFERMATA, array $extra = []): Prenotazione
    {
        $prenotazione = (new Prenotazione)->forceFill(array_merge([
            'id' => (string) Str::uuid(),
            'associazione_id' => $associazione->id,
            'evento_id' => (string) Str::uuid(),
            'codice' => 'PRN-2026-0042',
            'stato' => $stato,
            'posti' => 2,
            'importo_totale' => 20,
            'scadenza_pagamento_at' => now()->addHours(48),
            'created_at' => now(),
        ], $extra));
        $prenotazione->setRelation('associazione', $associazione);

        return $prenotazione;
    }

    private function saldoCampione(Associazione $associazione): PagamentoPrenotazione
    {
        return new PagamentoPrenotazione(['associazione_id' => $associazione->id, 'tipo' => PagamentoPrenotazione::SALDO, 'importo' => 14, 'entro' => now()->addWeek()]);
    }

    protected function eventoCampione(Associazione $associazione): Evento
    {
        $evento = (new Evento)->forceFill([
            'id' => (string) Str::uuid(),
            'associazione_id' => $associazione->id,
            'titolo' => 'Assemblea dei soci',
            'data_evento' => now()->addDays(7)->setTime(18, 30),
            'luogo' => 'Sede sociale',
            'capienza' => 100,
            'lista_attesa_attiva' => true,
        ]);
        $evento->setRelation('associazione', $associazione);

        return $evento;
    }

    protected function scadenzaCampione(Associazione $associazione): Scadenza
    {
        $scadenza = (new Scadenza)->forceFill([
            'id' => (string) Str::uuid(),
            'associazione_id' => $associazione->id,
            'titolo' => 'Rinnovo polizza assicurativa',
            'descrizione' => 'Verificare il preventivo prima del rinnovo.',
            'tipo_scadenza' => 'Adempimento',
            'priorita' => 'Alta',
            'data_scadenza' => now()->addDays(5),
            'promemoria_giorni' => 7,
        ]);
        $scadenza->setRelation('associazione', $associazione);

        return $scadenza;
    }
}
