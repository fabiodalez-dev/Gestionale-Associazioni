<?php

namespace App\Http\Controllers\Tessere;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tessere\CheckinTesseraRequest;
use App\Models\Evento;
use App\Models\EventoPartecipante;
use App\Models\Prenotazione;
use App\Services\EventiVita\PresenzeSociService;
use App\Services\Tessere\IdentificaSocio;
use App\Services\Tessere\RicercaSociCheckinService;
use App\Services\Tessere\SocioNonAmmessoException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Check-in dei soci agli eventi tramite scansione della tessera
 * (porta del flusso legacy checkin.php + POST /api/v1/eventi/{id}/checkin,
 * qui in area admin con sessione/tenant al posto della chiave API).
 */
class CheckinController extends Controller
{
    /**
     * Pagina check-in: selezione evento + scanner QR + input manuale.
     */
    public function index(): View
    {
        $eventi = Evento::query()
            ->orderByDesc('data_evento')
            ->limit(50)
            ->get(['id', 'titolo', 'data_evento', 'luogo']);

        return view('tessere.checkin', [
            'eventi' => $eventi,
        ]);
    }

    /**
     * Ricerca dei soci per nome per il check-in (pagina check-in, check-in
     * dell'evento e kiosk): stessa autorizzazione della registrazione.
     */
    public function cerca(Request $request, RicercaSociCheckinService $ricerca): JsonResponse
    {
        abort_unless(CheckinTesseraRequest::puoFareCheckin($request->user()), 403);

        return response()->json([
            'risultati' => $ricerca->cerca((string) $request->query('q', '')),
        ]);
    }

    /**
     * Registra il check-in (stato_partecipazione 'Confermato') e segna
     * l'eventuale prenotazione confermata del socio per lo stesso evento.
     * Identificazione socio: tessera_id (dal QR) → numero_tessera → numero_socio.
     */
    public function store(CheckinTesseraRequest $request, PresenzeSociService $presenze, IdentificaSocio $identifica): JsonResponse
    {
        $dati = $request->validated();
        $associazioneId = (string) session('associazione_id');

        /** @var Evento $evento */
        $evento = Evento::query()->findOrFail($dati['evento_id']);

        // Socio dalla tessera o dagli identificativi, attivo e con tessera valida
        try {
            $socio = $identifica->identifica($dati);
        } catch (SocioNonAmmessoException $e) {
            return $e->risposta();
        }

        // Prenotazione e partecipazione nella stessa transazione: un errore
        // sulla seconda scrittura annulla anche la prima
        $giaRegistrato = DB::transaction(function () use ($evento, $socio, $presenze, $request, $associazioneId): bool {
            $partecipante = EventoPartecipante::query()
                ->where('evento_id', $evento->id)
                ->where('socio_id', $socio->id)
                ->first();

            // La prenotazione del socio (account collegato) per l'evento risulta
            // arrivata per il suo posto (origine "tessera"): vita sociale,
            // feedback e statistiche contano la stessa presenza; il check-in si
            // annulla se il partecipante viene poi rimosso o non è più Confermato
            $presenze->segnaPrenotazioneDelSocio(
                $evento,
                $socio,
                $request->user()?->getAuthIdentifier(),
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

        if ($giaRegistrato) {
            return response()->json([
                'success' => true,
                'already_checked_in' => true,
                'message' => 'Socio già registrato per questo evento.',
                'socio' => [
                    'nome' => $socio->nome,
                    'cognome' => $socio->cognome,
                    'numero_socio' => $socio->numero_socio,
                ],
            ]);
        }

        return response()->json([
            'success' => true,
            'already_checked_in' => false,
            'message' => 'Check-in effettuato con successo.',
            'socio' => [
                'nome' => $socio->nome,
                'cognome' => $socio->cognome,
                'numero_socio' => $socio->numero_socio,
            ],
            'evento' => $evento->titolo,
        ]);
    }
}
