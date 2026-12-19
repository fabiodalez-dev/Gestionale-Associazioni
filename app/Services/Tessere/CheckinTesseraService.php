<?php

namespace App\Services\Tessere;

use App\Models\Evento;
use App\Models\EventoPartecipante;
use App\Models\Prenotazione;
use App\Models\Utente;
use App\Services\Carnet\CarnetCheckinService;
use App\Services\EventiVita\PresenzeSociService;
use App\Support\EsitoLettura;
use App\Support\ModalitaSportiva;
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
 * Eventi che richiedono un carnet (#102): nella stessa transazione si scala
 * un ingresso dal carnet del socio (CarnetCheckinService), solo quando il
 * check-in registra la presenza; senza un carnet valido il check-in è
 * rifiutato e non resta scritto niente. Un socio già presente non scala.
 * Senza la modalità ASD/SSD (#116) nessun evento richiede il carnet.
 */
class CheckinTesseraService
{
    public function __construct(
        private readonly PresenzeSociService $presenze,
        private readonly IdentificaSocio $identifica,
        private readonly CarnetCheckinService $carnet,
    ) {}

    /**
     * @param  array{socio_id?: ?string, tessera_id?: ?string, numero_tessera?: ?string, numero_socio?: ?string}  $identificativo
     * @param  Utente|null  $operatore  chi registra: senza il permesso di vedere il socio riceve un rifiuto generico
     */
    public function registra(Evento $evento, array $identificativo, ?string $utenteId, string $associazioneId, ?Utente $operatore = null): EsitoLettura
    {
        // Socio dagli identificativi, attivo e con tessera valida: stesse
        // verifiche e stessi messaggi di tutti gli scanner (IdentificaSocio)
        try {
            $socio = $this->identifica->identifica($identificativo);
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

        // Prenotazione, partecipazione e carnet nella stessa transazione: un
        // errore su una scrittura (o il carnet mancante) annulla le altre.
        // Ritentata su deadlock o riga cambiata dopo lo snapshot (lock sui
        // carnet con check-in concorrenti): ogni tentativo riparte da capo
        $carnet = null;
        $richiedeCarnet = $evento->richiede_carnet && ModalitaSportiva::attiva($evento->associazione_id);

        try {
            $giaRegistrato = DB::transaction(function () use ($evento, $socio, $utenteId, $associazioneId, $richiedeCarnet, &$carnet): bool {
                $carnet = null;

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

                if ($richiedeCarnet) {
                    $carnet = $this->carnet->scala($evento, $socio, $utenteId);
                }

                return false;
            }, 3);
        } catch (SocioNonAmmessoException $e) {
            $rifiuto = $e->rifiutoPer($operatore);

            return $this->errore(EsitoLettura::NON_VALIDO, $rifiuto['error'], $rifiuto['code'], $rifiuto['status']);
        }

        $datiSocio = [
            'nome' => $socio->nome,
            'cognome' => $socio->cognome,
            'numero_socio' => $socio->numero_socio,
        ];

        if ($giaRegistrato) {
            return new EsitoLettura(EsitoLettura::GIA_REGISTRATO, 'Socio già registrato per questo evento.', [
                'success' => true,
                'already_checked_in' => true,
                'message' => 'Socio già registrato per questo evento.',
                'socio' => $datiSocio,
            ]);
        }

        // Con il carnet lo scanner mostra anche gli ingressi rimasti
        $messaggio = 'Check-in effettuato con successo.';
        $corpo = [
            'success' => true,
            'already_checked_in' => false,
            'message' => $messaggio,
            'socio' => $datiSocio,
            'evento' => $evento->titolo,
        ];

        if ($carnet !== null) {
            $messaggio .= ' '.CarnetCheckinService::messaggio($carnet);
            $corpo['message'] = $messaggio;
            $corpo['carnet'] = CarnetCheckinService::datiRisposta($carnet);
        }

        return new EsitoLettura(EsitoLettura::REGISTRATO, $messaggio, $corpo);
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
