<?php

namespace App\Http\Controllers\Economia;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\ContaCassa;
use App\Models\Conto;
use App\Models\Giroconto;
use App\Models\Movimento;
use App\Rules\Iban;
use App\Services\Economia\ChiusuraEsercizio;
use App\Services\Economia\SaldiConti;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Conti e casse: saldi, giroconti, conta di cassa, conto dei movimenti già registrati. */
class ContoController extends Controller
{
    public function __construct(private readonly SaldiConti $saldi) {}

    public function index(): View
    {
        Gate::authorize('viewAny', Conto::class);
        $conti = Conto::query()->with('sede')->orderByDesc('attivo')->orderBy('nome')->get();

        return view('economia.conti.index', [
            'conti' => $conti,
            'saldi' => $conti->mapWithKeys(fn (Conto $c) => [$c->id => $this->saldi->al($c, $this->oggi())]),
            'daAssegnare' => Gate::allows('create', Conto::class) ? $this->daAssegnare() : collect(),
        ]);
    }

    public function show(Request $request, Conto $conto): View
    {
        Gate::authorize('view', $conto);
        $anno = (int) ($request->validate(['anno' => ['nullable', 'integer', 'min:2000', 'max:'.(now()->year + 1)]])['anno'] ?? now()->year);

        return view('economia.conti.show', [
            'conto' => $conto,
            'anno' => $anno,
            'estratto' => $this->saldi->estratto($conto, "{$anno}-01-01", "{$anno}-12-31"),
            'saldo' => $this->saldi->al($conto, $this->oggi()),
            'altri' => Conto::query()->where('attivo', true)->whereKeyNot($conto->id)->orderBy('nome')->get(),
            'conte' => $conto->conte()->with('registrataDa')->limit(12)->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', Conto::class);
        $conto = Conto::query()->create(['associazione_id' => $this->associazione()->id] + $this->dati($request));

        return redirect()->route('conti.show', $conto)->with('success', 'Conto aggiunto.');
    }

    public function update(Request $request, Conto $conto): RedirectResponse
    {
        Gate::authorize('update', $conto);
        $conto->update($this->dati($request) + ['attivo' => $request->boolean('attivo')]);

        return redirect()->route('conti.show', $conto)->with('success', 'Conto aggiornato.');
    }

    public function destroy(Conto $conto): RedirectResponse
    {
        Gate::authorize('delete', $conto);
        if ($conto->movimenti()->exists() || $conto->conte()->exists() || Giroconto::query()->where('da_conto_id', $conto->id)->orWhere('a_conto_id', $conto->id)->exists()) {
            return back()->with('error', 'Il conto ha già dei movimenti: togli la spunta «Attivo» invece di eliminarlo.');
        }
        $conto->delete();

        return redirect()->route('conti.index')->with('success', 'Conto eliminato.');
    }

    public function giroconto(Request $request, Conto $conto): RedirectResponse
    {
        Gate::authorize('muovi', $conto);
        $dati = $request->validate([
            'a_conto_id' => ['required', 'uuid', Rule::notIn([$conto->id])],
            'data' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$this->oggi()],
            'importo' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999999'],
            'descrizione' => ['nullable', 'string', 'max:200'],
        ], [], ['a_conto_id' => 'conto di arrivo']);
        // Con i global scope: solo conti dell'associazione e delle proprie sedi
        $arrivo = Conto::query()->findOrFail($dati['a_conto_id']);
        Gate::authorize('muovi', $arrivo);
        foreach ([$conto, $arrivo] as $c) {
            if ($c->saldo_dal->toDateString() > $dati['data']) {
                throw ValidationException::withMessages(['data' => "Il conto {$c->nome} parte dal {$c->saldo_dal->format('d/m/Y')}."]);
            }
        }
        DB::transaction(function () use ($conto, $dati, $request): void {
            ChiusuraEsercizio::controllaGiorno($conto->associazione_id, $dati['data']);
            Giroconto::query()->create($dati + ['associazione_id' => $conto->associazione_id, 'da_conto_id' => $conto->id, 'registrato_da' => $request->user()?->id]);
        });

        return redirect()->route('conti.show', $conto)->with('success', 'Giroconto registrato.');
    }

    public function eliminaGiroconto(Giroconto $giroconto): RedirectResponse
    {
        $conto = Conto::query()->findOrFail($giroconto->da_conto_id);
        Gate::authorize('annulla', $conto);
        Gate::authorize('annulla', Conto::query()->findOrFail($giroconto->a_conto_id));
        DB::transaction(function () use ($giroconto): void {
            ChiusuraEsercizio::controllaGiorno($giroconto->associazione_id, $giroconto->data->toDateString());
            $giroconto->delete();
        });

        return redirect()->route('conti.show', $conto)->with('success', 'Giroconto eliminato.');
    }

    public function conta(Request $request, Conto $conto): RedirectResponse
    {
        Gate::authorize('muovi', $conto);
        abort_unless($conto->tipo === Conto::CASSA, 404);
        $dati = $request->validate([
            'contato' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999'],
            'nota' => ['nullable', 'string', 'max:500'],
        ]);
        $atteso = $this->saldi->al($conto, $this->oggi()) ?? throw ValidationException::withMessages(['contato' => 'Il conto non è ancora partito.']);
        $conta = ContaCassa::query()->create($dati + ['associazione_id' => $conto->associazione_id, 'conto_id' => $conto->id, 'data' => $this->oggi(), 'atteso' => $atteso, 'registrata_da' => $request->user()?->id]);
        $differenza = $conta->differenza();

        return redirect()->route('conti.show', $conto)->with($differenza === 0.0 ? 'success' : 'warning', $differenza === 0.0
            ? 'Conta registrata: la cassa torna.'
            : 'Conta registrata: '.($differenza > 0 ? 'ci sono ' : 'mancano ').number_format(abs($differenza), 2, ',', '.').' € '.($differenza > 0 ? 'in più' : '').'. Se trovi il motivo, registra il movimento in prima nota.');
    }

    /** Dà un conto ai movimenti già registrati, un metodo di pagamento alla volta. */
    public function assegna(Request $request): RedirectResponse
    {
        Gate::authorize('create', Conto::class);
        $dati = $request->validate(['metodo' => ['nullable', 'string', 'max:50'], 'conto_id' => ['required', 'uuid']]);
        $conto = Conto::query()->findOrFail($dati['conto_id']);
        // Solo il collegamento: importi e date non cambiano, quindi va bene anche negli anni chiusi
        $numero = Movimento::query()->whereNull('conto_id')->whereDate('data', '>=', $conto->saldo_dal)
            // Il conto di una sede prende solo i movimenti di quella o di tutta l'associazione, come Conto::perMetodo
            ->when($conto->sede_id !== null, fn ($q) => $q->where(fn ($q) => $q->whereNull('sede_id')->orWhere('sede_id', $conto->sede_id)))
            // Un conto generale non prende i movimenti delle sedi che ne hanno uno loro
            ->when($conto->sede_id === null, fn ($q) => $q->where(fn ($q) => $q->whereNull('sede_id')->orWhereNotIn('sede_id', $this->sediConContoProprio($conto, $dati['metodo'] ?? null))))
            ->where(fn ($q) => filled($dati['metodo'] ?? null) ? $q->where('metodo', $dati['metodo']) : $q->whereNull('metodo')->orWhere('metodo', ''))
            ->update(['conto_id' => $conto->id]);

        return redirect()->route('conti.index')->with('success', $numero === 1 ? "1 movimento assegnato a {$conto->nome}." : "{$numero} movimenti assegnati a {$conto->nome}.");
    }

    /**
     * Sedi con un conto attivo dello stesso genere o che riceve quel metodo.
     *
     * @return list<string>
     */
    private function sediConContoProprio(Conto $conto, ?string $metodo): array
    {
        return array_values(Conto::query()->where('attivo', true)->whereNotNull('sede_id')->get()
            ->filter(fn (Conto $c) => $c->tipo === $conto->tipo || (filled($metodo) && in_array(mb_strtolower((string) $metodo), $c->elencoMetodi(), true)))
            ->map(fn (Conto $c) => (string) $c->sede_id)->unique()->all());
    }

    /**
     * Movimenti senza conto, raggruppati per metodo.
     *
     * @return Collection<int, object{metodo: string|null, numero: int, dal: string, al: string}>
     */
    private function daAssegnare(): Collection
    {
        $inizio = Conto::query()->min('saldo_dal');

        return $inizio === null ? collect() : Movimento::query()->whereNull('conto_id')->whereDate('data', '>=', $inizio)
            ->groupByRaw("NULLIF(metodo, '')")->selectRaw("NULLIF(metodo, '') as metodo, COUNT(*) as numero, MIN(data) as dal, MAX(data) as al")
            ->orderByDesc('numero')->toBase()->get();
    }

    /** @return array<string, mixed> */
    private function dati(Request $request): array
    {
        $request->merge(['iban' => filled($request->input('iban')) ? strtoupper(preg_replace('/\s+/', '', (string) $request->input('iban'))) : null]);

        return $request->validate([
            'nome' => ['required', 'string', 'max:100'],
            'tipo' => ['required', Rule::in(array_keys(Conto::TIPI))],
            'iban' => ['nullable', 'string', 'max:34', new Iban],
            'metodi' => ['nullable', 'string', 'max:255'],
            'saldo_iniziale' => ['required', 'numeric', 'decimal:0,2', 'min:-9999999999', 'max:9999999999'],
            'saldo_dal' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$this->oggi()],
            'sede_id' => ['nullable', 'uuid', Rule::exists('sedi', 'id')->where('associazione_id', $this->associazione()->id)],
        ], [], ['saldo_dal' => 'data del saldo iniziale']);
    }

    private function oggi(): string
    {
        return now('Europe/Rome')->toDateString();
    }

    private function associazione(): Associazione
    {
        return Associazione::query()->findOrFail((string) session('associazione_id'));
    }
}
