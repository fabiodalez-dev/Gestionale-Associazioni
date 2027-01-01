<?php

namespace App\Http\Controllers\DocumentiVerbaliScadenze;

use App\Http\Controllers\Controller;
use App\Http\Requests\DocumentiVerbaliScadenze\SalvaVerbaleRequest;
use App\Http\Requests\DocumentiVerbaliScadenze\StoreVerbaleFirmatarioRequest;
use App\Models\Evento;
use App\Models\Riunione;
use App\Models\Socio;
use App\Models\Utente;
use App\Models\Verbale;
use App\Models\VerbaleFirmatario;
use App\Services\Struttura\ModelliDelibera;
use App\Services\Verbali\FirmaVerbale;
use App\Services\Verbali\PdfVerbale;
use App\Support\OraItaliana;
use Closure;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Verbali di riunioni/assemblee (spec §2):
 * CRUD + workflow di approvazione one-shot, firmatari strutturati (estensione §6.2),
 * export PDF del singolo verbale (estensione §6.4), cestino (miglioramento 11).
 *
 * Irrigidimenti rispetto al legacy:
 * - la modifica di un verbale approvato è riservata agli admin e azzera l'approvazione;
 * - l'approvazione è riservata agli admin;
 * - delete/update verificano l'esistenza del record (404 se assente);
 * - dalla prima firma testo e allegati sono bloccati: si riapre, e le firme cadono.
 */
class VerbaleController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private readonly FirmaVerbale $firme) {}

    public function index(Request $request): View
    {
        $this->authorize('viewAny', Verbale::class);

        $search = trim((string) $request->query('search', ''));
        $type = (string) $request->query('type', 'all');
        $annoFiltro = is_numeric($request->query('anno')) ? (int) $request->query('anno') : null;

        $verbali = Verbale::query()
            ->with(['approvatoDa', 'firmatari.socio', 'firmatari.utente', 'evento'])
            // Ricerca full-text sul contenuto del verbale (f.17): titolo,
            // partecipanti, ordine del giorno e deliberazioni
            ->when($search !== '', function ($q) use ($search) {
                $q->where(function ($q) use ($search) {
                    $q->where('titolo', 'like', "%{$search}%")
                        ->orWhere('presenti', 'like', "%{$search}%")
                        ->orWhere('ordine_del_giorno', 'like', "%{$search}%")
                        ->orWhere('deliberazioni', 'like', "%{$search}%");
                });
            })
            ->when($type !== '' && $type !== 'all', fn ($q) => $q->where('tipo_riunione', $type))
            ->when($annoFiltro !== null, fn ($q) => $q->dellAnno((int) $annoFiltro))
            ->orderByDesc('data_riunione')
            ->orderByDesc('numero')
            ->paginate(25)
            ->withQueryString();

        // Edit flow legacy: ?edit=<uuid> precompila il form nel modal auto-aperto
        $verbaleInModifica = null;
        if ($request->filled('edit')) {
            $verbaleInModifica = Verbale::query()->find($request->query('edit'));
            $verbaleInModifica = $verbaleInModifica?->firmato() === false && $request->user()?->can('update', $verbaleInModifica) === true ? $verbaleInModifica : null;
        }

        // Gli elenchi servono solo ai moduli: chi legge e basta non li riceve
        $scrive = $request->user()?->can('create', Verbale::class) === true;
        $soci = $scrive ? Socio::query()->orderBy('cognome')->orderBy('nome')->get(['id', 'nome', 'cognome']) : collect();
        $utenti = $scrive ? Utente::query()
            ->where('associazione_id', session('associazione_id'))
            ->orderBy('nome')
            ->get(['id', 'nome', 'cognome']) : collect();

        // Eventi del tenant per il collegamento opzionale verbale↔evento (f.17)
        $eventi = $scrive ? Evento::query()
            ->orderByDesc('data_evento')
            ->limit(200)
            ->get(['id', 'titolo', 'data_evento']) : collect();

        return view('documenti-verbali-scadenze.verbali.index', [
            'verbali' => $verbali,
            'verbaleInModifica' => $verbaleInModifica,
            'modelliDelibera' => $request->user()?->can('create', Verbale::class)
                ? app(ModelliDelibera::class)->perVerbale($this->riunioneDi($verbaleInModifica))
                : [],
            'search' => $search,
            'type' => $type,
            'annoFiltro' => $annoFiltro,
            'anni' => $this->anniDisponibili(),
            'organi' => Verbale::query()->distinct()->orderBy('tipo_riunione')->pluck('tipo_riunione')->all(),
            'tipiRiunione' => Verbale::TIPI_RIUNIONE,
            'assemblee' => Verbale::ASSEMBLEE,
            'soci' => $soci,
            'utenti' => $utenti,
            'eventi' => $eventi,
        ]);
    }

    /** Riunione da cui nasce il verbale, se chi scrive la può vedere. */
    private function riunioneDi(?Verbale $verbale): ?Riunione
    {
        $riunione = $verbale === null ? null : Riunione::query()->with('votazioni')->where('verbale_id', $verbale->id)->first();

        return $riunione !== null && auth()->user()?->can('view', $riunione) === true ? $riunione : null;
    }

    public function store(SalvaVerbaleRequest $request): RedirectResponse
    {
        // Numerazione automatica per anno, es. 3/2026 (f.17): il numero è
        // assegnato in transazione; l'unique a DB su associazione+anno+numero
        // protegge dalle scritture concorrenti.
        $verbale = DB::transaction(function () use ($request): Verbale {
            $verbale = new Verbale($request->validated());

            $anno = (int) $verbale->data_riunione->year;
            $verbale->anno = $anno;
            $verbale->numero = Verbale::prossimoNumero($anno);
            $verbale->save();

            return $verbale;
        });

        return redirect()
            ->route('verbali.index')
            ->with('success', "Verbale n. {$verbale->numero_completo} aggiunto con successo!");
    }

    public function update(SalvaVerbaleRequest $request, Verbale $verbale): RedirectResponse
    {
        return $this->esito(fn (): string => DB::transaction(function () use ($request, $verbale): string {
            // Riletto sotto blocco: qualcuno può averlo appena firmato
            $verbale = Verbale::query()->lockForUpdate()->findOrFail($verbale->id);
            $verbale->controllaNonFirmato();
            $eraApprovato = (bool) $verbale->approvato;

            $verbale->fill($request->validated());

            // Se la data cambia anno, il verbale viene rinumerato nel nuovo anno (f.17)
            $nuovoAnno = (int) $verbale->data_riunione->year;
            if ($verbale->anno !== $nuovoAnno) {
                $verbale->anno = $nuovoAnno;
                $verbale->numero = Verbale::prossimoNumero($nuovoAnno);
            }

            // Irrigidimento spec §6: la modifica azzera l'approvazione
            if ($eraApprovato) {
                $verbale->azzeraApprovazione();
            }

            $verbale->save();

            return $eraApprovato
                ? 'Verbale aggiornato con successo! L\'approvazione è stata azzerata: il verbale va riapprovato.'
                : 'Verbale aggiornato con successo!';
        }));
    }

    /**
     * Approvazione one-shot (spec §2.3 F2): solo admin, solo se non già approvato.
     */
    public function approva(Request $request, Verbale $verbale): RedirectResponse
    {
        $this->authorize('approve', $verbale);

        if ($verbale->approvato) {
            return redirect()->route('verbali.index')->with('warning', 'Il verbale è già approvato.');
        }

        $verbale->update([
            'approvato' => true,
            'approvato_da' => $request->user()->id,
            'data_approvazione' => OraItaliana::oggi()->toDateString(),
        ]);

        return redirect()->route('verbali.index')->with('success', 'Verbale approvato con successo!');
    }

    /** Mostra ai soci un verbale di assemblea approvato, o lo toglie dalla loro area. */
    public function visibilita(Request $request, Verbale $verbale): RedirectResponse
    {
        $this->authorize('update', $verbale);
        $perSoci = (bool) $request->validate(['visibile_ai_soci' => ['required', 'boolean']])['visibile_ai_soci'];

        // Riletto sotto blocco: intanto qualcuno può averlo modificato, e non è più approvato
        $fatto = DB::transaction(function () use ($verbale, $perSoci): bool {
            $verbale = Verbale::query()->lockForUpdate()->findOrFail($verbale->id);
            if ($perSoci && (! $verbale->approvato || ! in_array($verbale->tipo_riunione, Verbale::ASSEMBLEE, true))) {
                return false;
            }

            return $verbale->update(['visibile_ai_soci' => $perSoci]);
        });

        return $fatto
            ? redirect()->route('verbali.index')->with('success', $perSoci ? 'I soci leggono il verbale nella loro area.' : 'Il verbale non è più visibile ai soci.')
            : redirect()->route('verbali.index')->with('error', 'Ai soci si mostrano solo i verbali di assemblea approvati.');
    }

    /**
     * Anni con verbali, per il filtro della lista (f.17) e per il libro.
     *
     * @return list<int>
     */
    private function anniDisponibili(): array
    {
        $senzaNumero = Verbale::query()->whereNull('anno')->distinct()->pluck('data_riunione')->map(fn ($data): int => (int) Carbon::parse($data)->year);

        return array_values(Verbale::query()->whereNotNull('anno')->distinct()->pluck('anno')
            ->map(fn ($anno): int => (int) $anno)->merge($senzaNumero)->unique()->sortDesc()->all());
    }

    public function destroy(Verbale $verbale): RedirectResponse
    {
        $this->authorize('delete', $verbale);

        return $this->esito(fn (): string => DB::transaction(function () use ($verbale): string {
            Verbale::query()->lockForUpdate()->findOrFail($verbale->id)->delete();

            return 'Verbale spostato nel cestino.';
        }));
    }

    /**
     * Esegue l'azione e torna all'elenco. Un rifiuto diventa un avviso: fra
     * gli errori del modulo aprirebbe la finestra del nuovo verbale.
     *
     * @param  Closure(): string  $azione  restituisce il messaggio di conferma
     */
    private function esito(Closure $azione): RedirectResponse
    {
        try {
            return redirect()->route('verbali.index')->with('success', $azione());
        } catch (ValidationException $e) {
            return redirect()->route('verbali.index')->with('error', $e->getMessage());
        }
    }

    public function cestino(): View
    {
        $this->authorize('viewAny', Verbale::class);

        $verbali = Verbale::onlyTrashed()
            ->orderByDesc('deleted_at')
            ->paginate(25);

        return view('documenti-verbali-scadenze.verbali.cestino', [
            'verbali' => $verbali,
        ]);
    }

    public function ripristina(string $id): RedirectResponse
    {
        /** @var Verbale $verbale */
        $verbale = Verbale::onlyTrashed()->findOrFail($id);

        $this->authorize('restore', $verbale);

        $verbale->restore();

        return redirect()->route('verbali.index')->with('success', 'Verbale ripristinato con successo!');
    }

    public function eliminaDefinitivamente(string $id): RedirectResponse
    {
        /** @var Verbale $verbale */
        $verbale = Verbale::onlyTrashed()->findOrFail($id);

        $this->authorize('forceDelete', $verbale);

        $verbale->forceDelete();

        return redirect()->route('verbali.cestino')->with('success', 'Verbale eliminato definitivamente.');
    }

    /**
     * Export PDF del singolo verbale (estensione §6.4): template dedicato
     * con intestazione associazione e riquadro firme.
     */
    public function pdf(Verbale $verbale, PdfVerbale $pdf): Response
    {
        $this->authorize('view', $verbale);

        return $pdf->scarica($verbale, conAllegati: true);
    }

    // ----- Firmatari strutturati (estensione §6.2) -----

    public function storeFirmatario(StoreVerbaleFirmatarioRequest $request, Verbale $verbale): RedirectResponse
    {
        $verbale->firmatari()->create([
            'associazione_id' => $verbale->associazione_id,
            'socio_id' => $request->validated('socio_id'),
            'utente_id' => $request->validated('utente_id'),
            'nome' => $request->validated('nome'),
            'ruolo' => $request->validated('ruolo'),
        ]);

        return redirect()->route('verbali.index')->with('success', 'Firmatario aggiunto con successo!');
    }

    /** Manda al firmatario il link personale per leggere e firmare. */
    public function invitaFirmatario(Verbale $verbale, VerbaleFirmatario $firmatario): RedirectResponse
    {
        $this->authorize('update', $verbale);
        abort_if($firmatario->verbale_id !== $verbale->id, 404);

        return $this->esito(function () use ($firmatario): string {
            $this->firme->invita($firmatario);

            return 'Link per la firma inviato a '.$firmatario->nominativo.'.';
        });
    }

    /** Annulla le firme per poter correggere il testo. */
    public function riapri(Verbale $verbale): RedirectResponse
    {
        $this->authorize('update', $verbale);

        return $this->esito(function () use ($verbale): string {
            $cade = $verbale->approvato ? ' Va anche approvato di nuovo'.($verbale->visibile_ai_soci ? ' e i soci non lo leggono più' : '').'.' : '';
            $this->firme->riapri($verbale);

            return 'Verbale riaperto: le firme sono annullate e vanno raccolte di nuovo.'.$cade;
        });
    }

    /**
     * Segna una firma raccolta su carta. Con il codice firma solo la persona, dal suo link.
     */
    public function firmaFirmatario(Verbale $verbale, VerbaleFirmatario $firmatario): RedirectResponse
    {
        $this->authorize('update', $verbale);
        abort_if($firmatario->verbale_id !== $verbale->id, 404);

        return $this->esito(function () use ($firmatario): string {
            $this->firme->segnaSuCarta($firmatario);

            return 'Firma su carta registrata.';
        });
    }

    public function destroyFirmatario(Verbale $verbale, VerbaleFirmatario $firmatario): RedirectResponse
    {
        $this->authorize('update', $verbale);
        abort_if($firmatario->verbale_id !== $verbale->id, 404);

        return $this->esito(fn (): string => DB::transaction(function () use ($verbale, $firmatario): string {
            Verbale::query()->lockForUpdate()->findOrFail($verbale->id);
            VerbaleFirmatario::query()->findOrFail($firmatario->id)->delete();

            return 'Firmatario rimosso con successo!';
        }));
    }
}
