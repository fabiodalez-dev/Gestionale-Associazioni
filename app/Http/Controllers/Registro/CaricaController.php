<?php

namespace App\Http\Controllers\Registro;

use App\Http\Controllers\Controller;
use App\Http\Requests\Registro\SalvaCaricaRequest;
use App\Models\Associazione;
use App\Models\Carica;
use App\Models\Riunione;
use App\Models\Socio;
use App\Services\Struttura\ConflittiService;
use App\Support\OraItaliana;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Organi sociali (f.16 del piano vita sociale): gestione delle cariche
 * per tenant (ruolo, socio, inizio/fine mandato, note) con vista delle
 * cariche attive e dello storico, e avviso dei mandati in scadenza nei
 * prossimi 90 giorni (lo stesso alert compare in dashboard).
 *
 * Conflitti di interesse (issue #11): accanto alle cariche attive lo stato
 * della dichiarazione annuale, visibile solo a chi gestisce le riunioni
 * (stessa riservatezza del registro dei conflitti); alla nuova nomina, con
 * la raccolta dell'anno in corso, la richiesta parte subito al titolare.
 */
class CaricaController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly ConflittiService $conflitti,
    ) {}

    public function index(Request $request): View
    {
        $this->authorize('viewAny', Carica::class);

        $oggi = OraItaliana::oggi()->toDateString();

        $attive = Carica::query()
            ->attive()
            ->with(['socio' => fn ($q) => $q->withTrashed()])
            ->orderBy('ruolo')
            ->orderBy('inizio')
            ->get();

        // Storiche: mandato concluso (fine nel passato)
        $storiche = Carica::query()
            ->whereNotNull('fine')
            ->whereDate('fine', '<', $oggi)
            ->with(['socio' => fn ($q) => $q->withTrashed()])
            ->orderByDesc('fine')
            ->paginate(25, ['*'], 'storiche')
            ->withQueryString();

        $inScadenza = Carica::query()
            ->inScadenza()
            ->with(['socio' => fn ($q) => $q->withTrashed()])
            ->orderBy('fine')
            ->get();

        // Edit flow legacy: ?edit=<uuid> precompila il form nel modal auto-aperto
        $caricaInModifica = null;
        if ($request->filled('edit')) {
            $caricaInModifica = Carica::query()->find($request->query('edit'));
        }

        // Stato della dichiarazione sui conflitti: anno della raccolta in
        // corso o, senza raccolta, anno corrente
        $dichiarazioni = null;
        $annoDichiarazioni = null;
        $associazione = $this->associazione($request);

        if ($associazione !== null && $request->user()?->can('viewAny', Riunione::class)) {
            $annoDichiarazioni = $this->conflitti->annoRaccolta($associazione) ?? (int) OraItaliana::oggi()->year;
            $dichiarazioni = $this->conflitti->statoDichiarazioni($associazione, $annoDichiarazioni, $attive->pluck('socio_id'));
        }

        $soci = Socio::query()
            ->ammessi()
            ->orderBy('cognome')
            ->orderBy('nome')
            ->get(['id', 'nome', 'cognome', 'numero_socio']);

        return view('registro.organi-sociali.index', [
            'attive' => $attive,
            'storiche' => $storiche,
            'inScadenza' => $inScadenza,
            'caricaInModifica' => $caricaInModifica,
            'soci' => $soci,
            'ruoli' => Carica::RUOLI,
            'dichiarazioni' => $dichiarazioni,
            'annoDichiarazioni' => $annoDichiarazioni,
        ]);
    }

    public function store(SalvaCaricaRequest $request): RedirectResponse
    {
        $carica = Carica::create($request->validated());

        $messaggio = 'Carica registrata con successo!';
        $dichiarazione = $this->conflitti->testoNomina($this->conflitti->richiediANuovoTitolare($carica), $carica);

        if ($dichiarazione !== null) {
            $messaggio .= ' '.$dichiarazione;
        }

        return redirect()->route('organi-sociali.index')->with('success', $messaggio);
    }

    public function update(SalvaCaricaRequest $request, Carica $carica): RedirectResponse
    {
        $socioPrecedente = $carica->socio_id;
        $carica->update($request->validated());

        $messaggio = 'Carica aggiornata con successo!';

        // Cambio di titolare: è una nuova nomina anche per la dichiarazione
        // sui conflitti di interesse
        if ($carica->socio_id !== $socioPrecedente) {
            $dichiarazione = $this->conflitti->testoNomina($this->conflitti->richiediANuovoTitolare($carica), $carica);

            if ($dichiarazione !== null) {
                $messaggio .= ' '.$dichiarazione;
            }
        }

        return redirect()->route('organi-sociali.index')->with('success', $messaggio);
    }

    public function destroy(Request $request, Carica $carica): RedirectResponse
    {
        $this->authorize('delete', $carica);

        $carica->delete();

        return redirect()->route('organi-sociali.index')->with('success', 'Carica eliminata con successo!');
    }

    /**
     * Associazione corrente (selezionata in sessione o dell'utente); null
     * per il super admin nella vista globale.
     */
    private function associazione(Request $request): ?Associazione
    {
        $id = session('associazione_id') ?? $request->user()?->associazione_id;

        return $id !== null ? Associazione::query()->find($id) : null;
    }
}
