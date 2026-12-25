<?php

namespace App\Services\Tessere;

use App\Models\Associazione;
use App\Models\Evento;
use App\Models\EventoPartecipante;
use App\Models\Prenotazione;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Asd\CarnetSenzaIngressiException;
use App\Services\Asd\CarnetService;
use App\Services\Asd\EsitoScalo;
use App\Services\EventiVita\PresenzeSociService;
use App\Settings\AsdSettings;
use App\Support\EsitoLettura;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Check-in di un socio a un evento con la tessera (estratto da
 * CheckinController::store per l'importazione da file, issue #66).
 *
 * Identificazione del socio con IdentificaSocio: socio_id (ricerca per
 * nome, #50) → tessera_id (dal QR) → numero_tessera → numero_socio.
 * Registra la partecipazione "Confermato" e segna l'eventuale prenotazione
 * confermata del socio per lo stesso evento, nella stessa transazione. Il corpo dell'esito è la risposta JSON dello scanner.
 *
 * Lezioni dei corsi (modalità ASD/SSD, issue #83): al primo check-in il
 * carnet del socio scala un ingresso nella stessa transazione (uno per
 * lezione, anche con letture ripetute); senza ingressi né abbonamento il
 * check-in passa con un avviso o, se l'associazione lo ha scelto, è
 * rifiutato (codice carnet_senza_ingressi) e nulla viene scritto.
 */
class CheckinTesseraService
{
    public function __construct(
        private readonly PresenzeSociService $presenze,
        private readonly IdentificaSocio $identifica,
        private readonly CarnetService $carnet,
    ) {}

    /**
     * @param  array{socio_id?: ?string, tessera_id?: ?string, numero_tessera?: ?string, numero_socio?: ?string}  $identificativo
     * @param  Utente|null  $operatore  chi registra: senza il permesso di vedere il socio riceve un rifiuto generico
     */
    public function registra(Evento $evento, array $identificativo, ?string $utenteId, string $associazioneId, ?Utente $operatore = null): EsitoLettura
    {
        if ($evento->isAnnullato()) {
            return $this->errore(EsitoLettura::NON_VALIDO, 'Evento annullato: nessun check-in.', 'evento_annullato', 400);
        }

        // Lezione di un corso con la modalità ASD attiva: certificato secondo
        // l'ambito scelto, carnet scalato al primo check-in
        $asd = $this->impostazioniAsd($associazioneId);
        $lezione = $asd !== null && $evento->isLezione();

        // Socio dagli identificativi, attivo e con tessera valida: stesse
        // verifiche e stessi messaggi di tutti gli scanner (IdentificaSocio)

        try {
            $socio = $this->identifica->identifica($identificativo, $asd === null || $asd->certificatoPerCheckin($lezione));
        } catch (SocioNonAmmessoException $e) {
            // L'addetto al check-in non vede l'anagrafica (#74): il rifiuto non
            // dice se il socio è sospeso, radiato o con la tessera scaduta. Chi
            // vede il socio riceve il motivo preciso, come prima.
            $rifiuto = $e->rifiutoPer($operatore);

            return $this->errore(
                $e->codice === SocioNonAmmessoException::NON_TROVATO ? EsitoLettura::NON_TROVATO : EsitoLettura::NON_VALIDO,
                $rifiuto['error'],
                $rifiuto['code'],
                $rifiuto['status'],
            );
        }

        // Prenotazione e partecipazione nella stessa transazione: un errore
        // sulla seconda scrittura annulla anche la prima. Per le lezioni i
        // carnet del socio si bloccano per primi (prima di ogni lettura non
        // bloccante): un check-in concorrente dello stesso socio vede lo
        // scalo di questo
        try {
            [$giaRegistrato, $scalo] = $this->registraSocio($evento, $socio, $utenteId, $operatore);
        } catch (CarnetSenzaIngressiException $e) {
            return $this->errore(EsitoLettura::NON_VALIDO, $e->getMessage(), CarnetSenzaIngressiException::CODICE, 400);
        }

        $datiSocio = [
            'nome' => $socio->nome,
            'cognome' => $socio->cognome,
            'numero_socio' => $socio->numero_socio,
        ];

        // Avvisi sul certificato medico (modalità ASD): dato sanitario, solo
        // a chi può vedere il socio
        $avvisi = $operatore !== null && $operatore->can('view', $socio)
            ? $this->identifica->avvisi($socio, $asd === null || $asd->certificatoPerCheckin($lezione))
            : [];
        // Lezione senza ingressi (modalità avviso): non è un dato sanitario,
        // lo vede chiunque registri il check-in
        if ($scalo !== null && $scalo->senzaIngressi()) {
            $avvisi[] = EsitoScalo::avvisoSenzaIngressi();
        }

        if ($giaRegistrato) {
            return new EsitoLettura(EsitoLettura::GIA_REGISTRATO, 'Socio già registrato per questo evento.', [
                'success' => true,
                'already_checked_in' => true,
                'message' => 'Socio già registrato per questo evento.',
                'socio' => $datiSocio,
            ] + ($avvisi !== [] ? ['avvisi' => $avvisi] : []));
        }

        $messaggio = trim('Check-in effettuato con successo. '.($scalo?->messaggio() ?? ''));

        return new EsitoLettura(EsitoLettura::REGISTRATO, $messaggio, [
            'success' => true,
            'already_checked_in' => false,
            'message' => $messaggio,
            'socio' => $datiSocio,
            'evento' => $evento->titolo,
        ] + ($avvisi !== [] ? ['avvisi' => $avvisi] : [])
          + ($scalo?->scalato() && $scalo->carnet !== null ? ['carnet' => [
              'nome' => $scalo->carnet->nome,
              'ingressi_residui' => $scalo->carnet->ingressi_residui,
          ]] : []));
    }

    /**
     * Presenza di un socio già scelto, con lo scalo del carnet per le
     * lezioni. Con $controlla vale anche l'ammissione al check-in (socio
     * attivo, tessera, certificato), che registra() ha già fatto.
     *
     * @return array{bool, ?EsitoScalo} già presente, esito dello scalo
     *
     * @throws CarnetSenzaIngressiException
     * @throws SocioNonAmmessoException
     */
    public function registraSocio(Evento $evento, Socio $socio, ?string $utenteId = null, ?Utente $operatore = null, bool $controlla = false): array
    {
        $associazioneId = $evento->associazione_id;
        $asd = $this->impostazioniAsd($associazioneId);
        $lezione = $asd !== null && $evento->isLezione();
        if ($controlla) {
            $this->identifica->ammesso($socio, $asd === null || $asd->certificatoPerCheckin($lezione));
        }

        return DB::transaction(function () use ($evento, $socio, $utenteId, $associazioneId, $lezione, $asd, $operatore): array {
            if ($lezione) {
                $this->carnet->bloccaCarnet($socio);
            }

            $giaRegistrato = $this->registraPartecipazione($evento, $socio, $utenteId, $associazioneId);

            // Anche per chi risulta già Confermato: la conferma può venire
            // dall'elenco partecipanti, senza check-in. Lo scalo è
            // idempotente (un ingresso già scalato non si riscala)
            $scalo = $lezione
                ? $this->carnet->scalaPerLezione($socio, $evento, $operatore)
                : null;

            if ($scalo !== null && $scalo->senzaIngressi() && $asd->carnet_senza_ingressi === AsdSettings::CARNET_BLOCCO) {
                // Annulla anche la partecipazione appena registrata
                throw new CarnetSenzaIngressiException;
            }

            return [$giaRegistrato, $scalo];
        });
    }

    /**
     * Partecipazione "Confermato" del socio e prenotazione segnata come
     * arrivata. Vero se il socio risultava già registrato.
     */
    private function registraPartecipazione(Evento $evento, Socio $socio, ?string $utenteId, string $associazioneId): bool
    {
        $partecipante = EventoPartecipante::query()
            ->where('evento_id', $evento->id)
            ->where('socio_id', $socio->id)
            ->first();

        // La prenotazione del socio (account collegato) per l'evento risulta
        // arrivata per il suo posto (origine "tessera"): vita sociale,
        // feedback e statistiche contano la stessa presenza; il check-in si
        // annulla se il partecipante viene poi rimosso o non è più Confermato
        $this->presenze->segnaPrenotazioneDelSocio(
            $evento,
            $socio,
            $utenteId,
            Prenotazione::CHECKIN_ORIGINE_TESSERA,
        );

        if ($partecipante !== null && $partecipante->stato_partecipazione === EventoPartecipante::STATO_CONFERMATO) {
            return true;
        }

        if ($partecipante !== null) {
            $partecipante->update([
                'stato_partecipazione' => EventoPartecipante::STATO_CONFERMATO,
                'data_conferma' => now(),
            ]);
        } else {
            try {
                EventoPartecipante::create([
                    'associazione_id' => $associazioneId,
                    'evento_id' => $evento->id,
                    'socio_id' => $socio->id,
                    'stato_partecipazione' => EventoPartecipante::STATO_CONFERMATO,
                    'data_conferma' => now(),
                ]);
            } catch (UniqueConstraintViolationException $e) {
                // Riga creata in parallelo (altra scansione o operazione
                // admin, unique evento+socio): riletta con lock, perché la
                // lettura iniziale della transazione può non vederla
                $partecipante = EventoPartecipante::query()
                    ->where('evento_id', $evento->id)
                    ->where('socio_id', $socio->id)
                    ->lockForUpdate()
                    ->first();

                if ($partecipante === null) {
                    throw $e;
                }

                if ($partecipante->stato_partecipazione === EventoPartecipante::STATO_CONFERMATO) {
                    return true;
                }

                $partecipante->update([
                    'stato_partecipazione' => EventoPartecipante::STATO_CONFERMATO,
                    'data_conferma' => now(),
                ]);
            }
        }

        return false;
    }

    /** Impostazioni di corsi e carnet, null se i corsi sono spenti; il certificato lo controlla IdentificaSocio, solo con la modalità ASD. */
    private function impostazioniAsd(string $associazioneId): ?AsdSettings
    {
        return Associazione::query()->find($associazioneId)?->corsi();
    }

    private function errore(string $esito, string $messaggio, string $codice, int $stato): EsitoLettura
    {
        return new EsitoLettura($esito, $messaggio, [
            'success' => false,
            'error' => $messaggio,
            'code' => $codice,
        ], $stato);
    }
}
