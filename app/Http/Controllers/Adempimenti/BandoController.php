<?php

namespace App\Http\Controllers\Adempimenti;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\Bando;
use App\Models\Movimento;
use App\Models\Progetto;
use App\Models\SpesaBando;
use App\Models\Utente;
use App\Services\Adempimenti\FascicoloBando;
use App\Services\Adempimenti\RendicontoBando;
use App\Services\RegistroAttivita\Annota;
use App\Services\Struttura\LogoAssociazione;
use App\Support\OraItaliana;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as Documento;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Bandi e contributi, dalla domanda al rendiconto.
 */
class BandoController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private readonly RendicontoBando $rendiconto, private readonly FascicoloBando $fascicolo) {}

    public function index(): View
    {
        $this->authorize('viewAny', Bando::class);

        return view('adempimenti.bandi', [
            'bandi' => Bando::query()->withSum('spese', 'importo')->orderByRaw("stato = 'non_vinto'")->orderByDesc('scade_il')->paginate(25),
            'progetti' => Progetto::query()->orderBy('nome')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', Bando::class);

        return redirect()->route('bandi.show', Bando::create($this->valida($request)))->with('success', 'Bando aggiunto.');
    }

    public function show(Request $request, Bando $bando): View
    {
        $this->authorize('view', $bando);
        // Chi segue i progetti ma non l'economia vede i totali, non i movimenti
        $economia = (bool) $request->user()?->can('viewAny', Movimento::class);

        return view('adempimenti.bando', [
            'bando' => $bando,
            'voci' => $this->rendiconto->voci($bando),
            'volontari' => $this->rendiconto->volontariato($bando),
            'economia' => $economia,
            'avvisi' => $economia ? $this->rendiconto->avvisi($bando) : [],
            'senzaGiustificativo' => $economia ? $this->fascicolo->senzaGiustificativo($bando) : collect(),
            'spese' => $economia ? $bando->spese()->with('movimento')->get()->sortBy(fn (SpesaBando $s) => $s->movimento?->data?->toDateString())->values() : collect(),
            'candidati' => $economia ? $this->rendiconto->candidati($bando) : collect(),
            'progetti' => Progetto::query()->orderBy('nome')->get(),
        ]);
    }

    public function update(Request $request, Bando $bando): RedirectResponse
    {
        $this->authorize('update', $bando);

        $bando->update($this->valida($request));

        return redirect()->route('bandi.show', $bando)->with('success', 'Bando salvato.');
    }

    public function destroy(Bando $bando): RedirectResponse
    {
        $this->authorize('delete', $bando);

        $bando->delete();

        return redirect()->route('bandi.index')->with('success', 'Bando eliminato. I movimenti restano in prima nota.');
    }

    public function imputa(Request $request, Bando $bando): RedirectResponse
    {
        $this->authorize('update', $bando);
        $this->authorize('viewAny', Movimento::class);

        $dati = $request->validate([
            'movimento_id' => ['required', 'uuid'],
            'voce' => ['required', Rule::in(array_column($bando->voci ?? [], 'nome'))],
            'importo' => ['nullable', 'decimal:0,2', 'min:0.01', 'max:9999999999'],
        ], [], ['movimento_id' => 'movimento']);
        $this->rendiconto->imputa($bando, $dati['movimento_id'], $dati['voce'], isset($dati['importo']) ? (string) $dati['importo'] : null);

        return redirect()->route('bandi.show', $bando)->with('success', 'Spesa aggiunta al rendiconto.');
    }

    public function togli(Bando $bando, SpesaBando $spesa): RedirectResponse
    {
        $this->authorize('update', $bando);
        $this->authorize('viewAny', Movimento::class);
        abort_unless($spesa->bando_id === $bando->id, 404);

        $spesa->delete();

        return redirect()->route('bandi.show', $bando)->with('success', 'Spesa tolta dal rendiconto.');
    }

    public function pdf(Bando $bando): Response
    {
        $this->authorize('view', $bando);
        $this->authorize('viewAny', Movimento::class);

        return $this->prospetto($bando)->download('rendiconto-bando.pdf');
    }

    /** Prospetto, elenco delle spese e pezze giustificative, da consegnare all'ente (#383). */
    public function fascicolo(Request $request, Bando $bando): BinaryFileResponse
    {
        $this->authorize('view', $bando);
        $this->authorize('viewAny', Movimento::class);
        /** @var Utente $utente */
        $utente = $request->user();
        $zip = $this->fascicolo->zip($bando, $utente, $this->prospetto($bando)->output());
        Annota::esportazione($bando, 'Fascicolo di rendicontazione', $bando->spese()->count());

        return response()->download($zip, 'fascicolo-'.(Str::slug($bando->titolo) ?: 'bando').'.zip', ['Content-Type' => 'application/zip'])->deleteFileAfterSend();
    }

    private function prospetto(Bando $bando): Documento
    {
        $associazione = $this->associazione();

        return Pdf::loadView('adempimenti.pdf.bando', [
            'bando' => $bando,
            'voci' => $this->rendiconto->voci($bando),
            'volontari' => $this->rendiconto->volontariato($bando),
            'avvisi' => $this->rendiconto->avvisi($bando),
            'spese' => $this->fascicolo->spese($bando),
            'associazione' => $associazione,
            'logoImg' => app(LogoAssociazione::class)->imgPdf($associazione, 'height:50px; width:auto;'),
        ])->setOption('isRemoteEnabled', false);
    }

    /**
     * @return array<string, mixed>
     */
    private function valida(Request $request): array
    {
        // Righe di preventivo lasciate vuote
        $request->merge(['voci' => array_values(array_filter((array) $request->input('voci', []), fn (mixed $v) => is_array($v) && filled($v['nome'] ?? null)))]);

        return $request->validate([
            'titolo' => ['required', 'string', 'max:200'],
            'ente' => ['required', 'string', 'max:150'],
            'url' => ['nullable', 'url:http,https', 'max:500'],
            'stato' => ['required', Rule::in(array_keys(Bando::STATI))],
            'scade_il' => ['nullable', 'date_format:Y-m-d'],
            'importo_richiesto' => ['nullable', 'decimal:0,2', 'min:0', 'max:9999999999'],
            'importo_assegnato' => ['nullable', 'decimal:0,2', 'min:0', 'max:9999999999'],
            'spese_dal' => ['nullable', 'date_format:Y-m-d', 'required_with:spese_al'],
            'spese_al' => ['nullable', 'date_format:Y-m-d', 'required_with:spese_dal', 'after_or_equal:spese_dal'],
            'rendiconto_entro' => ['nullable', 'date_format:Y-m-d'],
            'rendicontato_il' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.OraItaliana::oggi()->toDateString()],
            'progetto_id' => ['nullable', Rule::exists('progetti', 'id')->where('associazione_id', (string) session('associazione_id'))],
            'voci' => ['array', 'max:30'],
            'voci.*.nome' => ['required', 'string', 'max:100', 'distinct:ignore_case'],
            'voci.*.importo' => ['required', 'decimal:0,2', 'min:0', 'max:9999999999'],
            'note' => ['nullable', 'string', 'max:5000'],
        ], [], ['spese_dal' => 'inizio delle spese', 'spese_al' => 'fine delle spese', 'progetto_id' => 'progetto', 'voci.*.nome' => 'voce', 'voci.*.importo' => 'importo della voce']);
    }

    private function associazione(): Associazione
    {
        return Associazione::query()->findOrFail((string) session('associazione_id'));
    }
}
