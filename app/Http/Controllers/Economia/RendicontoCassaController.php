<?php

namespace App\Http\Controllers\Economia;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\CategoriaMovimento;
use App\Models\Esercizio;
use App\Models\RendicontoCassa;
use App\Models\Riunione;
use App\Services\Adempimenti\ControlloSoglie;
use App\Services\Economia\CalendarioEsercizi;
use App\Services\Economia\PrimaNotaService;
use App\Services\Economia\RendicontoPerCassa;
use App\Services\Economia\SaldiConti;
use App\Services\Struttura\LogoAssociazione;
use App\Services\VolontariTurni\ValoreVolontariato;
use App\Settings\EnteSettings;
use App\Support\VociRendiconto;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Rendiconto per cassa degli enti del Terzo settore (Modelli D ed E):
 * anteprima e PDF per esercizio, voce ministeriale di ogni categoria della
 * prima nota, saldi di cassa e banca dell'ultimo giorno.
 */
class RendicontoCassaController extends Controller
{
    use AuthorizesRequests;

    public function index(Request $request, PrimaNotaService $primaNota, SaldiConti $saldiConti, ValoreVolontariato $volontariato, ControlloSoglie $soglie): View
    {
        $this->authorize('viewAny', RendicontoCassa::class);

        $associazione = $this->associazione();
        $primaNota->seedCategorie($associazione->id);

        $calendario = CalendarioEsercizi::per($associazione);
        $rendiconto = new RendicontoPerCassa($this->anno($request), $calendario);
        $modello = $this->modello($request);
        $personalita = $associazione->impostazioni(EnteSettings::class)->personalita_giuridica;
        $categorie = CategoriaMovimento::query()->withCount('movimenti')->orderBy('tipo')->orderBy('nome')->get();

        $esercizi = Esercizio::query()->with(['chiusoDa', 'riapertoDa', 'riunione'])->whereDate('al', $calendario->al($rendiconto->anno))->latest('chiuso_il')->get();

        return view('economia.rendiconto.index', [
            'esercizio' => $esercizi->firstWhere('riaperto_il', null),
            'riaperture' => $esercizi->whereNotNull('riaperto_il'),
            'assemblee' => Riunione::query()->dopoEsercizio($calendario->al($rendiconto->anno))->orderByDesc('data_ora')->limit(20)->get(),
            'fiscali' => $calendario->finito($rendiconto->anno)
                ? array_filter($soglie->fiscali($associazione, $rendiconto->anno), fn (array $v) => $v['stato'] !== ControlloSoglie::OK)
                : [],
            'rendiconto' => $rendiconto,
            'associazione' => $associazione,
            'modello' => $modello,
            'personalita' => $personalita,
            'daiConti' => array_map(fn (int $a) => $calendario->finito($a) ? $saldiConti->perRendiconto($calendario->al($a)->toDateString()) : ['cassa' => null, 'banca' => null], [$rendiconto->anno, $rendiconto->anno - 1]),
            'contiFuori' => array_map(fn (int $a) => $saldiConti->fuoriDalRendiconto($calendario->al($a)->toDateString()), [$rendiconto->anno, $rendiconto->anno - 1]),
            'limiteSuperato' => $rendiconto->limiteSuperato($modello, $personalita),
            'categorie' => $categorie,
            'volontari' => $volontariato->totali(...$calendario->giorni($rendiconto->anno)),
            // Solo per le categorie senza voce: si salvano su conferma
            'proposte' => $categorie->whereNull('voce_rendiconto')
                ->mapWithKeys(fn (CategoriaMovimento $c) => [$c->id => VociRendiconto::proposta($c)])
                ->filter()
                ->all(),
        ]);
    }

    /**
     * Nuova categoria: la pagina "Categorie e IVA" esiste solo con la modalità
     * ASD/SSD, ma imposte, giroconti o attività diverse servono a ogni ente.
     */
    public function creaCategoria(Request $request): RedirectResponse
    {
        $this->authorize('creaCategoria', RendicontoCassa::class);

        $dati = $request->validate([
            'tipo' => ['required', Rule::in(CategoriaMovimento::TIPI)],
            'nome' => ['required', 'string', 'max:100', Rule::unique('categorie_movimento', 'nome')
                ->where('associazione_id', $this->associazione()->id)
                ->where('tipo', (string) $request->input('tipo'))],
        ], ['nome.unique' => 'Esiste già una categoria con questo nome e tipo.']);

        CategoriaMovimento::create($dati);

        return $this->ritorno($request)->with('success', 'Categoria creata: ora scegli la sua voce.');
    }

    /** Voce ministeriale di ogni categoria. */
    public function classifica(Request $request): RedirectResponse
    {
        $this->authorize('gestisci', RendicontoCassa::class);

        $categorie = CategoriaMovimento::query()->get()->keyBy('id');
        $regole = ['voci' => ['required', 'array']];
        foreach ($categorie as $id => $categoria) {
            $regole['voci.'.$id] = ['nullable', 'string', Rule::in(VociRendiconto::codici($categoria->tipo))];
        }
        // validate() scarta gli id che non sono categorie dell'associazione
        $voci = $request->validate($regole, ['voci.*.in' => 'Voce non valida per questa categoria.'])['voci'];

        DB::transaction(function () use ($categorie, $voci): void {
            foreach ($categorie as $id => $categoria) {
                if (array_key_exists($id, $voci)) {
                    $categoria->update(['voce_rendiconto' => $voci[$id]]);
                }
            }
        });

        return $this->ritorno($request)->with('success', 'Voci del rendiconto salvate.');
    }

    /** Saldi alla fine dell'esercizio e del precedente, annotazioni. */
    public function dati(Request $request): RedirectResponse
    {
        $this->authorize('gestisci', RendicontoCassa::class);

        // La banca può essere in rosso, la cassa no
        $cassa = ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999'];
        $banca = ['nullable', 'numeric', 'decimal:0,2', 'min:-9999999999', 'max:9999999999'];
        $dati = $request->validate([
            'anno' => ['required', 'integer', 'min:2000', 'max:'.(now()->year + 1)],
            'saldo_cassa' => $cassa,
            'saldo_banca' => $banca,
            'saldo_cassa_precedente' => $cassa,
            'saldo_banca_precedente' => $banca,
            'annotazioni' => ['nullable', 'string', 'max:5000'],
        ]);

        $anno = (int) $dati['anno'];
        $tenant = ['associazione_id' => $this->associazione()->id];

        DB::transaction(function () use ($anno, $dati, $tenant): void {
            // Stesso blocco della chiusura
            $calendario = CalendarioEsercizi::per(Associazione::query()->whereKey($tenant['associazione_id'])->lockForUpdate()->first());
            if (Esercizio::chiusoIl($tenant['associazione_id'], $calendario->al($anno)) !== null) {
                throw ValidationException::withMessages(['anno' => 'L\'esercizio '.$calendario->etichetta($anno).' è chiuso: saldi e annotazioni restano quelli approvati.']);
            }
            $precedente = $anno - 1;
            if (Esercizio::chiusoIl($tenant['associazione_id'], $calendario->al($precedente)) !== null) {
                $salvato = RendicontoCassa::query()->where('anno', $precedente)->first();
                foreach (['saldo_cassa', 'saldo_banca'] as $campo) {
                    $nuovo = $dati[$campo.'_precedente'] ?? null;
                    if ((string) $salvato?->getAttribute($campo) !== ($nuovo === null ? '' : number_format((float) $nuovo, 2, '.', ''))) {
                        throw ValidationException::withMessages([$campo.'_precedente' => 'L\'esercizio '.$calendario->etichetta($precedente).' è chiuso: i suoi saldi non si cambiano.']);
                    }
                }
            }
            RendicontoCassa::query()->updateOrCreate($tenant + ['anno' => $anno], [
                'saldo_cassa' => $dati['saldo_cassa'] ?? null,
                'saldo_banca' => $dati['saldo_banca'] ?? null,
                'annotazioni' => $dati['annotazioni'] ?? null,
            ]);
            RendicontoCassa::query()->updateOrCreate($tenant + ['anno' => $anno - 1], [
                'saldo_cassa' => $dati['saldo_cassa_precedente'] ?? null,
                'saldo_banca' => $dati['saldo_banca_precedente'] ?? null,
            ]);
        });

        return $this->ritorno($request)->with('success', 'Saldi e annotazioni salvati.');
    }

    public function pdf(Request $request): Response
    {
        $this->authorize('viewAny', RendicontoCassa::class);

        $associazione = $this->associazione();
        $anno = $this->anno($request);
        $modello = $this->modello($request);
        $calendario = CalendarioEsercizi::per($associazione);

        return Pdf::loadView('economia.rendiconto.pdf', [
            'rendiconto' => new RendicontoPerCassa($anno, $calendario),
            'chiusura' => Esercizio::chiusoIl($associazione->id, $calendario->al($anno)),
            'modello' => $modello,
            'associazione' => $associazione,
            'logoImg' => app(LogoAssociazione::class)->imgPdf($associazione, 'height:60px; width:auto;'),
        ])->setOption('isRemoteEnabled', false)->download("rendiconto-per-cassa-{$anno}-modello-{$modello}.pdf");
    }

    private function associazione(): Associazione
    {
        return Associazione::query()->findOrFail((string) session('associazione_id'));
    }

    /** Anno richiesto; di norma l'ultimo chiuso, quello da rendicontare. */
    private function anno(Request $request): int
    {
        $anno = filter_var($request->query('anno'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 2000, 'max_range' => now()->year + 1]]);

        return $anno === false ? CalendarioEsercizi::delTenant()->corrente() - 1 : $anno;
    }

    private function modello(Request $request): string
    {
        return $request->query('modello') === 'E' ? 'E' : 'D';
    }

    private function ritorno(Request $request): RedirectResponse
    {
        return redirect()->route('rendiconto-cassa.index', [
            'anno' => (int) $request->input('anno') ?: CalendarioEsercizi::delTenant()->corrente() - 1,
            'modello' => $request->input('modello') === 'E' ? 'E' : 'D',
        ]);
    }
}
