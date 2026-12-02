<?php

namespace App\Services\Tessere;

use App\Models\Evento;
use App\Models\EventoPartecipante;
use App\Models\Prenotazione;
use App\Models\Socio;
use App\Models\Tessera;
use App\Services\EventiVita\PresenzeSociService;
use App\Support\EsitoLettura;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Check-in di un socio a un evento con la tessera (estratto da
 * CheckinController::store per l'importazione da file, issue #66).
 *
 * Identificazione del socio: tessera_id (dal QR) → numero_tessera →
 * numero_socio. Registra la partecipazione "Confermato" e segna l'eventuale
 * prenotazione confermata del socio per lo stesso evento, nella stessa
 * transazione. Il corpo dell'esito è la risposta JSON dello scanner.
 */
class CheckinTesseraService
{
    public function __construct(private readonly PresenzeSociService $presenze) {}

    /**
     * @param  array{tessera_id?: ?string, numero_tessera?: ?string, numero_socio?: ?string}  $identificativo
     */
    public function registra(Evento $evento, array $identificativo, ?string $utenteId, string $associazioneId): EsitoLettura
    {
        $socioId = null;

        if (! empty($identificativo['tessera_id'])) {
            $socioId = Tessera::query()
                ->whereKey($identificativo['tessera_id'])
                ->value('socio_id');
        }

        if ($socioId === null && ! empty($identificativo['numero_tessera'])) {
            $socioId = Tessera::query()
                ->where('numero_tessera', $identificativo['numero_tessera'])
                ->orderByDesc('anno_validita')
                ->value('socio_id');
        }

        if ($socioId === null && ! empty($identificativo['numero_socio'])) {
            $socioId = Socio::query()
                ->where('numero_socio', $identificativo['numero_socio'])
                ->value('id');
        }

        if ($socioId === null) {
            return $this->errore(EsitoLettura::NON_TROVATO, 'Socio non identificato. Fornisci tessera, numero tessera o numero socio.', 'socio_not_found', 404);
        }

        /** @var Socio|null $socio */
        $socio = Socio::query()->find($socioId);

        if ($socio === null) {
            return $this->errore(EsitoLettura::NON_TROVATO, 'Socio non trovato nell\'associazione.', 'socio_not_found', 404);
        }

        if (! $socio->isAttivo()) {
            return $this->errore(EsitoLettura::NON_VALIDO, 'Il socio non è attivo (stato: '.$socio->stato.').', 'socio_not_active', 400);
        }

        // Socio con tessere ma nessuna valida (scadute, annullate, sospese):
        // il tesseramento non è stato rinnovato, il check-in va rifiutato con
        // lo stesso criterio della verifica pubblica (Tessera::isValida).
        // Un socio senza alcuna tessera emessa resta identificabile per numero socio.
        // Tutte le tessere del socio, anche fuori dal perimetro di sede
        // dell'operatore: una tessera valida emessa altrove vale comunque
        $tessereSocio = Tessera::withoutGlobalScopes()
            ->where('associazione_id', $socio->associazione_id)
            ->where('socio_id', $socio->id);

        if ((clone $tessereSocio)->exists() && ! (clone $tessereSocio)->valide()->exists()) {
            return $this->errore(EsitoLettura::NON_VALIDO, 'Tessera scaduta o non rinnovata: il socio non ha una tessera valida.', 'tessera_non_valida', 400);
        }

        // Prenotazione e partecipazione nella stessa transazione: un errore
        // sulla seconda scrittura annulla anche la prima
        $giaRegistrato = DB::transaction(function () use ($evento, $socio, $utenteId, $associazioneId): bool {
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
        });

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

        return new EsitoLettura(EsitoLettura::REGISTRATO, 'Check-in effettuato con successo.', [
            'success' => true,
            'already_checked_in' => false,
            'message' => 'Check-in effettuato con successo.',
            'socio' => $datiSocio,
            'evento' => $evento->titolo,
        ]);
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
