<?php

namespace App\Http\Controllers\Tessere;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tessere\CheckinFileRequest;
use App\Http\Requests\Tessere\CheckinTesseraRequest;
use App\Models\Evento;
use App\Models\Riunione;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Utente;
use App\Services\Prenotazioni\CheckinBigliettoService;
use App\Services\Tessere\CheckinTesseraService;
use App\Services\Tessere\CodiceCheckin;
use App\Services\Tessere\RicercaSociCheckinService;
use App\Support\AccessoCheckin;
use App\Support\EsitoLettura;
use App\Support\OraItaliana;
use App\Support\RiepilogoLettureFile;
use Illuminate\Database\Eloquent\Builder;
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
    public function index(Request $request): View
    {
        /** @var Utente $utente */
        $utente = $request->user();
        abort_unless(AccessoCheckin::puoVedere($utente), 403);

        // Evento::query() resta nel perimetro di sede dell'utente (le sue
        // sedi più gli eventi di tutta l'associazione)
        $eventi = Evento::query()
            ->orderByDesc('data_evento')
            ->limit(50)
            ->get(['id', 'titolo', 'data_evento', 'luogo']);

        // Assemblee vicine con l'appello (issue #74): l'addetto al check-in
        // non ha il menu delle riunioni, ci arriva da qui
        $assemblee = Riunione::query()
            ->whereIn('organo', [Riunione::ORGANO_ASSEMBLEA_ORDINARIA, Riunione::ORGANO_ASSEMBLEA_STRAORDINARIA])
            ->where('stato', '!=', Riunione::STATO_ANNULLATA)
            ->whereBetween('data_ora', [OraItaliana::giorno()->subDays(7)->startOfDay(), OraItaliana::giorno()->addDays(30)->endOfDay()])
            ->orderBy('data_ora')
            ->limit(10)
            ->get()
            ->filter(fn (Riunione $riunione) => $utente->can('appello', $riunione))
            ->values();

        return view('tessere.checkin', [
            'eventi' => $eventi,
            'assemblee' => $assemblee,
            'uscita' => $utente->can('viewAny', Tessera::class) ? route('tessere.index') : route('dashboard'),
        ]);
    }

    /**
     * Ricerca dei soci per nome per il check-in (pagina check-in, check-in
     * dell'evento e kiosk): stessa autorizzazione della registrazione.
     */
    public function cerca(Request $request, RicercaSociCheckinService $ricerca): JsonResponse
    {
        abort_unless(CheckinTesseraRequest::puoFareCheckin($request->user()), 403);

        // Chi non vede l'anagrafica (addetto al check-in, #74) trova solo i
        // soci attivi e non cerca per email o telefono, come al kiosk
        $vedeSoci = $request->user()?->can('viewAny', Socio::class) ?? false;

        return response()->json([
            'risultati' => $ricerca->cerca(
                (string) $request->query('q', ''),
                $vedeSoci ? null : function (Builder $query): void {
                    $query->where('stato', Socio::STATO_ATTIVO);
                },
                $vedeSoci,
            ),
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
            self::operatore($request),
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
        $operatore = self::operatore($request);

        $riepilogo = new RiepilogoLettureFile;

        foreach ($request->codici() as $riga => $codice) {
            if ($riepilogo->ripetuto(CodiceCheckin::chiave($codice))) {
                continue;
            }

            $classificato = CodiceCheckin::classifica($codice);

            $esito = match ($classificato['tipo'] ?? null) {
                CodiceCheckin::BIGLIETTO => $biglietti->registra($classificato['dati'], $evento->id, $utenteId, $operatore),
                CodiceCheckin::TESSERA => $tessere->registra($evento, $classificato['dati'], $utenteId, $associazioneId, $operatore),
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

    private static function operatore(Request $request): ?Utente
    {
        $utente = $request->user();

        return $utente instanceof Utente ? $utente : null;
    }
}
