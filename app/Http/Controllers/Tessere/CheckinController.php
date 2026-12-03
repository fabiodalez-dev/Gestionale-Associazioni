<?php

namespace App\Http\Controllers\Tessere;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tessere\CheckinFileRequest;
use App\Http\Requests\Tessere\CheckinTesseraRequest;
use App\Models\Evento;
use App\Services\Prenotazioni\CheckinBigliettoService;
use App\Services\Tessere\CheckinTesseraService;
use App\Services\Tessere\CodiceCheckin;
use App\Services\Tessere\RicercaSociCheckinService;
use App\Support\EsitoLettura;
use App\Support\RiepilogoLettureFile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Check-in dei soci agli eventi tramite scansione della tessera
 * (porta del flusso legacy checkin.php + POST /api/v1/eventi/{id}/checkin,
 * qui in area admin con sessione/tenant al posto della chiave API).
 *
 * La logica sta in CheckinTesseraService (e CheckinBigliettoService per i
 * biglietti), condivisa con l'importazione da file del lettore (#66).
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
     * Identificazione socio: socio_id (ricerca per nome, #50) → tessera_id
     * (dal QR) → numero_tessera → numero_socio.
     */
    public function store(CheckinTesseraRequest $request, CheckinTesseraService $checkin): JsonResponse
    {
        $dati = $request->validated();

        /** @var Evento $evento */
        $evento = Evento::query()->findOrFail($dati['evento_id']);

        $esito = $checkin->registra(
            $evento,
            [
                'socio_id' => $dati['socio_id'] ?? null,
                'tessera_id' => $dati['tessera_id'] ?? null,
                'numero_tessera' => $dati['numero_tessera'] ?? null,
                'numero_socio' => $dati['numero_socio'] ?? null,
            ],
            self::idUtente($request->user()?->getAuthIdentifier()),
            (string) session('associazione_id'),
        );

        return response()->json($esito->corpo, $esito->stato);
    }

    /**
     * Check-in da un file del lettore (.txt/.csv): ogni riga è una tessera
     * (QR, numero tessera o numero socio) o un biglietto (QR o codice PRN),
     * riconosciuti come fa lo scanner. Un codice ripetuto nel file conta
     * una volta sola.
     */
    public function importa(
        CheckinFileRequest $request,
        CheckinTesseraService $tessere,
        CheckinBigliettoService $biglietti,
    ): RedirectResponse {
        /** @var Evento $evento */
        $evento = Evento::query()->findOrFail($request->validated('evento_id'));
        $utenteId = self::idUtente($request->user()?->getAuthIdentifier());
        $associazioneId = (string) session('associazione_id');

        $riepilogo = new RiepilogoLettureFile;

        foreach ($request->codici() as $riga => $codice) {
            if ($riepilogo->ripetuto(CodiceCheckin::chiave($codice))) {
                continue;
            }

            $classificato = CodiceCheckin::classifica($codice);

            $esito = match ($classificato['tipo'] ?? null) {
                CodiceCheckin::BIGLIETTO => $biglietti->registra($classificato['dati'], $evento->id, $utenteId),
                CodiceCheckin::TESSERA => $tessere->registra($evento, $classificato['dati'], $utenteId, $associazioneId),
                default => new EsitoLettura(EsitoLettura::NON_VALIDO, 'Codice non riconosciuto.'),
            };

            $riepilogo->aggiungi($riga, $codice, $esito);
        }

        return redirect()
            ->route('tessere.checkin')
            ->with('esito_file', $riepilogo->perSessione('Check-in da file per "'.$evento->titolo.'"'));
    }

    private static function idUtente(mixed $id): ?string
    {
        return $id === null ? null : (string) $id;
    }
}
