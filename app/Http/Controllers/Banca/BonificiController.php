<?php

namespace App\Http\Controllers\Banca;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\Bonifico;
use App\Models\Conto;
use App\Models\DistintaBonifici;
use App\Services\RegistroAttivita\Annota;
use App\Services\Sepa\BonificiInUscita;
use App\Services\Sepa\FileBonificiSepa;
use App\Settings\SepaSettings;
use App\Support\OraItaliana;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Bonifici in uscita: rimborsi e fatture da pagare con un file per la banca.
 */
class BonificiController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private readonly BonificiInUscita $bonifici) {}

    public function index(): View
    {
        $this->authorize('viewAny', DistintaBonifici::class);

        [$pagabili, $altri] = $this->bonifici->daPagare(coperti: Gate::denies('create', DistintaBonifici::class))->partition(fn (array $v): bool => $v['motivo'] === null);

        return view('bonifici.index', [
            'pagabili' => $pagabili,
            'altri' => $altri,
            'conti' => $this->conti()->get(),
            'distinte' => DistintaBonifici::query()->withCount('bonifici')->orderByRaw('eseguita_il is not null')->orderByDesc('esecuzione_il')->orderByDesc('created_at')->paginate(25),
            'associazione' => $this->associazione(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', DistintaBonifici::class);

        $dati = $request->validate([
            'conto_id' => ['required', 'uuid'],
            'esecuzione_il' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.OraItaliana::oggi()->toDateString(), 'before:'.OraItaliana::oggi()->addYear()->toDateString()],
            'voci' => ['required', 'array', 'max:500'],
            'voci.*' => ['string', 'regex:/^(rimborso|fattura):[a-f0-9\-]{36}:[a-f0-9]{32}$/'],
        ], ['voci.required' => 'Scegli almeno un pagamento.', 'esecuzione_il.after_or_equal' => 'La data dei bonifici non può essere passata.'], ['conto_id' => 'conto', 'esecuzione_il' => 'data dei bonifici']);

        $distinta = $this->bonifici->crea($this->associazione(), $this->conti()->findOrFail($dati['conto_id']), Carbon::parse($dati['esecuzione_il']), array_values($dati['voci']));

        return redirect()->route('bonifici.show', $distinta)->with('success', 'Distinta creata: controlla i conti, scarica il file e caricalo sul sito della banca.');
    }

    public function show(DistintaBonifici $distinta): View
    {
        $this->authorize('view', $distinta);

        return view('bonifici.show', ['distinta' => $distinta->load('conto'), 'bonifici' => $distinta->bonifici()->with('documento')->orderBy('beneficiario')->get()]);
    }

    public function file(DistintaBonifici $distinta, FileBonificiSepa $file): Response|RedirectResponse
    {
        $this->authorize('update', $distinta);
        // Una volta partita non si riscarica: ricaricarla in banca pagherebbe due volte
        abort_if($distinta->iniziata(), 403, 'La distinta è già stata eseguita.');
        $daMandare = $distinta->bonifici()->where('esito', '!=', Bonifico::ESITO_RESPINTO)->get();
        if ($daMandare->isEmpty() || $daMandare->contains(fn (Bonifico $b): bool => $b->iban === null || $b->beneficiario === null)) {
            return redirect()->route('bonifici.show', $distinta)->withErrors(['distinta' => 'Il file non si può più rifare: gli IBAN sono stati cancellati o i bonifici sono tutti respinti.']);
        }

        $xml = $file->genera($distinta, $this->associazione());
        Annota::esportazione($distinta, 'File dei bonifici per la banca', $daMandare->count());

        return response($xml, 200, [
            'Content-Type' => 'application/xml',
            'Content-Disposition' => 'attachment; filename="bonifici-'.$distinta->esecuzione_il->toDateString().'.xml"',
        ]);
    }

    public function esegui(Request $request, DistintaBonifici $distinta): RedirectResponse
    {
        $this->authorize('update', $distinta);
        abort_if($distinta->eseguita_il !== null, 403, 'La distinta è già chiusa.');

        $dati = $request->validate([
            'data' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.OraItaliana::oggi()->toDateString(), 'after_or_equal:'.$distinta->nataIl()],
            'respinti' => ['array'],
            'respinti.*' => ['uuid'],
        ], ['data.before_or_equal' => 'I bonifici si registrano quando la banca li ha eseguiti.', 'data.after_or_equal' => 'La data non può essere prima di quella in cui è nata la distinta.']);
        $avvisi = $this->bonifici->esegui($distinta, $dati['data'], array_values($dati['respinti'] ?? []), (string) $request->user()?->getAuthIdentifier());

        $risposta = redirect()->route('bonifici.show', $distinta);

        return $avvisi === [] ? $risposta->with('success', 'Bonifici registrati, anche in prima nota.') : $risposta->withErrors($avvisi);
    }

    public function destroy(DistintaBonifici $distinta): RedirectResponse
    {
        $this->authorize('delete', $distinta);
        DB::transaction(function () use ($distinta): void {
            // Bloccati: intanto qualcuno potrebbe registrarli
            $distinta->bonifici()->lockForUpdate()->pluck('id');
            abort_if($distinta->refresh()->iniziata(), 403, 'Una distinta con bonifici già eseguiti non si elimina.');
            $distinta->delete();
        });

        return redirect()->route('bonifici.index')->with('success', 'Distinta eliminata. Se avevi già caricato il file in banca, annullalo anche lì.');
    }

    public function impostazioni(Request $request): RedirectResponse
    {
        $associazione = $this->associazione();
        $this->authorize('manageSettings', $associazione);

        $associazione->sepa()->aggiorna($request->validate(['versione_bonifici' => ['required', Rule::in(array_keys(SepaSettings::VERSIONI_BONIFICI))]]));

        return redirect()->route('bonifici.index')->with('success', 'Formato del file salvato.');
    }

    /** @return Builder<Conto> */
    private function conti(): Builder
    {
        return Conto::query()->where('attivo', true)->where('tipo', 'banca')->whereNotNull('iban')->orderBy('nome');
    }

    private function associazione(): Associazione
    {
        return Associazione::query()->findOrFail((string) session('associazione_id'));
    }
}
