<?php

namespace App\Http\Controllers\Adempimenti;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\ElencoTrasparenza;
use App\Models\Movimento;
use App\Models\VoceTrasparenza;
use App\Services\Economia\RendicontoPerCassa;
use App\Support\SoglieDiLegge;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Contributi pubblici e compensi da mettere in Trasparenza. Si prepara
 * l'elenco dell'anno e va sul sito solo con una conferma; finché è
 * pubblicato non si modifica.
 */
class ElencoTrasparenzaController extends Controller
{
    /**
     * Voci del rendiconto con i contributi di enti pubblici. Restano fuori i
     * contratti (sono corrispettivi) e il cinque per mille (è un beneficio
     * generale, con le sue regole): circolare Ministero del lavoro 6/2021.
     */
    private const VOCI_CONTRIBUTI = ['A.8', 'B.4'];

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', ElencoTrasparenza::class);
        $anno = (int) ($request->validate(['anno' => ['nullable', 'integer', 'min:2018', 'max:'.now()->year]])['anno'] ?? now()->year - 1);
        $elenchi = ElencoTrasparenza::query()->with('voci')->where('anno', $anno)->get()->keyBy('tipo');

        return view('adempimenti.trasparenza', [
            'anno' => $anno,
            'associazione' => $this->associazione(),
            'elenchi' => $elenchi,
            'proposte' => $this->proposte($anno, $elenchi->get(ElencoTrasparenza::CONTRIBUTI)),
            'entrate' => (new RendicontoPerCassa($anno))->entrate($anno),
            'sogliaCompensi' => SoglieDiLegge::COMPENSI_PUBBLICATI,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('gestisci', ElencoTrasparenza::class);
        $contributi = $request->input('tipo') === ElencoTrasparenza::CONTRIBUTI;
        $dati = $request->validate([
            'tipo' => ['required', Rule::in(array_keys(ElencoTrasparenza::TIPI))],
            'anno' => ['required', 'integer', 'min:2018', 'max:'.now()->year],
            'soggetto' => ['required', 'string', 'max:200'],
            'codice_fiscale' => ['nullable', Rule::prohibitedIf(! $contributi), 'string', 'max:16', 'regex:/^[A-Za-z0-9]+$/'],
            'importo' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999999'],
            // Conta l'anno di incasso, non quello di competenza
            'incassato_il' => [$contributi ? 'required' : 'nullable', 'date', 'after_or_equal:'.$request->integer('anno').'-01-01', 'before_or_equal:'.$request->integer('anno').'-12-31'],
            'causale' => ['required', 'string', 'max:500'],
            'movimento_id' => ['nullable', 'uuid', Rule::prohibitedIf(! $contributi)],
        ], [], ['incassato_il' => 'data di incasso', 'soggetto' => $contributi ? 'ente' : 'carica o persona']);

        $this->sulElenco($dati['tipo'], (int) $dati['anno'], function (ElencoTrasparenza $elenco) use ($dati): void {
            if (filled($dati['movimento_id'] ?? null) && ! $this->proposte($elenco->anno, $elenco)->contains('id', $dati['movimento_id'])) {
                throw ValidationException::withMessages(['movimento_id' => 'Questo movimento è già nell\'elenco o non è un contributo pubblico dell\'anno.']);
            }
            $elenco->voci()->create(['associazione_id' => $elenco->associazione_id] + collect($dati)->except(['tipo', 'anno'])->all());
        });

        return $this->ritorno((int) $dati['anno'])->with('success', 'Voce aggiunta.');
    }

    public function destroy(VoceTrasparenza $voce): RedirectResponse
    {
        Gate::authorize('gestisci', ElencoTrasparenza::class);
        $elenco = $voce->elenco()->firstOrFail();
        $this->sulElenco($elenco->tipo, $elenco->anno, fn () => $voce->delete());

        return $this->ritorno($elenco->anno)->with('success', 'Voce tolta.');
    }

    public function pubblica(Request $request, ElencoTrasparenza $elenco): RedirectResponse
    {
        Gate::authorize('gestisci', ElencoTrasparenza::class);
        $request->validate(['conferma' => ['accepted']], ['conferma.accepted' => 'Conferma che questi dati possono andare sul sito.']);
        $this->sulElenco($elenco->tipo, $elenco->anno, function (ElencoTrasparenza $elenco) use ($request): void {
            if (! $elenco->voci()->exists()) {
                throw ValidationException::withMessages(['conferma' => 'L\'elenco è vuoto.']);
            }
            $elenco->update(['pubblicato_il' => now(), 'pubblicato_da' => $request->user()?->id]);
        });

        return $this->ritorno($elenco->anno)->with('success', 'Elenco pubblicato in Trasparenza.');
    }

    public function ritira(ElencoTrasparenza $elenco): RedirectResponse
    {
        Gate::authorize('gestisci', ElencoTrasparenza::class);
        $elenco->update(['pubblicato_il' => null, 'pubblicato_da' => null]);

        return $this->ritorno($elenco->anno)->with('success', 'Elenco tolto dal sito: ora puoi modificarlo.');
    }

    /**
     * Agisce sull'elenco dell'anno, bloccato e non pubblicato.
     *
     * @param  callable(ElencoTrasparenza): mixed  $azione
     */
    private function sulElenco(string $tipo, int $anno, callable $azione): void
    {
        DB::transaction(function () use ($tipo, $anno, $azione): void {
            $chiave = ['associazione_id' => $this->associazione()->id, 'tipo' => $tipo, 'anno' => $anno];
            ElencoTrasparenza::query()->firstOrCreate($chiave);
            $elenco = ElencoTrasparenza::query()->where($chiave)->lockForUpdate()->firstOrFail();
            if ($elenco->pubblicato_il !== null) {
                throw ValidationException::withMessages(['elenco' => 'L\'elenco è sul sito: toglilo prima di modificarlo.']);
            }
            $azione($elenco);
        });
    }

    /**
     * Entrate dell'anno classificate come contributi di enti pubblici e non
     * ancora nell'elenco.
     *
     * @return Collection<int, Movimento>
     */
    private function proposte(int $anno, ?ElencoTrasparenza $elenco): Collection
    {
        return Movimento::query()->where('tipo', Movimento::TIPO_ENTRATA)
            ->whereDate('data', '>=', "{$anno}-01-01")->whereDate('data', '<=', "{$anno}-12-31")
            ->whereHas('categoria', fn ($q) => $q->whereIn('voce_rendiconto', self::VOCI_CONTRIBUTI))
            ->when($elenco !== null, fn ($q) => $q->whereNotIn('id', $elenco->voci()->reorder()->whereNotNull('movimento_id')->select('movimento_id')))
            ->orderBy('data')->orderBy('id')->limit(100)->get()->toBase();
    }

    private function ritorno(int $anno): RedirectResponse
    {
        return redirect()->route('elenchi-trasparenza.index', ['anno' => $anno]);
    }

    private function associazione(): Associazione
    {
        return Associazione::query()->findOrFail((string) session('associazione_id'));
    }
}
