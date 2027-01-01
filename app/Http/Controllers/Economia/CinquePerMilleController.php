<?php

namespace App\Http\Controllers\Economia;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\ContributoCinquePerMille;
use App\Models\SpesaCinquePerMille;
use App\Services\Economia\RendicontoCinquePerMille;
use App\Services\Struttura\LogoAssociazione;
use App\Support\OraItaliana;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Cinque per mille: contributi per anno finanziario, uscite di prima nota
 * imputate alle macrovoci, scadenze e prospetto PDF con i dati da riportare
 * sui modelli ministeriali A e B.
 */
class CinquePerMilleController extends Controller
{
    use AuthorizesRequests;

    public function index(): View
    {
        $this->authorize('viewAny', ContributoCinquePerMille::class);

        return view('economia.cinque-per-mille.index', [
            'contributi' => ContributoCinquePerMille::query()->orderByDesc('anno_finanziario')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', ContributoCinquePerMille::class);

        $contributo = ContributoCinquePerMille::create($this->valida($request));

        return redirect()->route('cinque-per-mille.show', $contributo)->with('success', 'Contributo registrato: ora imputa le spese.');
    }

    public function show(ContributoCinquePerMille $contributo): View
    {
        $this->authorize('view', $contributo);

        $rendiconto = new RendicontoCinquePerMille($contributo);

        return view('economia.cinque-per-mille.show', [
            'contributo' => $contributo,
            'rendiconto' => $rendiconto,
            'avvisi' => $rendiconto->avvisi(),
            'candidati' => $rendiconto->candidati(),
        ]);
    }

    public function update(Request $request, ContributoCinquePerMille $contributo): RedirectResponse
    {
        $this->authorize('update', $contributo);

        $contributo->update($this->valida($request, $contributo));

        return redirect()->route('cinque-per-mille.show', $contributo)->with('success', 'Contributo aggiornato.');
    }

    public function destroy(ContributoCinquePerMille $contributo): RedirectResponse
    {
        $this->authorize('delete', $contributo);

        $contributo->delete();

        return redirect()->route('cinque-per-mille.index')->with('success', 'Contributo eliminato. I movimenti di prima nota restano.');
    }

    public function imputa(Request $request, ContributoCinquePerMille $contributo): RedirectResponse
    {
        $this->authorize('update', $contributo);

        /** @var array{movimento_id: string, macrovoce: string, importo_spesa?: string|null, descrizione?: string|null, da_accantonamento?: bool} $dati */
        $dati = $request->validate([
            'movimento_id' => ['required', 'uuid'],
            'macrovoce' => ['required', 'string', Rule::in(array_map('strval', array_keys(ContributoCinquePerMille::MACROVOCI)))],
            // Nome diverso dall'importo del contributo: i due moduli stanno nella stessa pagina
            'importo_spesa' => ['nullable', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999999'],
            'descrizione' => ['nullable', 'string', 'max:255'],
            'da_accantonamento' => ['boolean'],
        ], [], ['movimento_id' => 'movimento', 'importo_spesa' => 'importo']);

        (new RendicontoCinquePerMille($contributo))->imputa($dati);

        return redirect()->route('cinque-per-mille.show', $contributo)->with('success', 'Spesa imputata.');
    }

    public function togli(ContributoCinquePerMille $contributo, SpesaCinquePerMille $spesa): RedirectResponse
    {
        $this->authorize('update', $contributo);
        abort_unless($spesa->contributo_id === $contributo->id, 404);

        $spesa->delete();

        return redirect()->route('cinque-per-mille.show', $contributo)->with('success', 'Spesa tolta dal rendiconto.');
    }

    public function pdf(ContributoCinquePerMille $contributo): Response
    {
        $this->authorize('view', $contributo);

        $associazione = Associazione::query()->findOrFail($contributo->associazione_id);
        $rendiconto = new RendicontoCinquePerMille($contributo);

        return Pdf::loadView('economia.cinque-per-mille.pdf', [
            'contributo' => $contributo,
            'rendiconto' => $rendiconto,
            'avvisi' => $rendiconto->avvisi(),
            'associazione' => $associazione,
            'logoImg' => app(LogoAssociazione::class)->imgPdf($associazione, 'height:60px; width:auto;'),
        ])->setOption('isRemoteEnabled', false)->download("cinque-per-mille-{$contributo->anno_finanziario}.pdf");
    }

    /**
     * @return array<string, mixed>
     */
    private function valida(Request $request, ?ContributoCinquePerMille $contributo = null): array
    {
        $fatto = ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.OraItaliana::oggi()->toDateString(), 'after_or_equal:data_percezione'];

        $dati = $request->validate([
            'anno_finanziario' => ['required', 'integer', 'min:2006', 'max:'.OraItaliana::oggi()->year, Rule::unique('contributi_cinque_per_mille')
                ->where('associazione_id', $contributo->associazione_id ?? (string) session('associazione_id'))
                ->ignore($contributo?->id)],
            'importo' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999999'],
            'data_percezione' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.OraItaliana::oggi()->toDateString()],
            'spese_dal' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:data_percezione'],
            'accantonamento' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'lte:importo'],
            'delibera' => ['nullable', 'string', 'max:255'],
            'finalita_accantonamento' => ['nullable', 'string', 'max:5000'],
            'relazione' => ['nullable', 'string', 'max:20000'],
            'redatto_il' => $fatto,
            'trasmesso_il' => $fatto,
            'pubblicato_il' => $fatto,
            'comunicato_il' => $fatto,
            'accantonamento_rendicontato_il' => $fatto,
        ], ['anno_finanziario.unique' => 'Il contributo di questo anno finanziario è già registrato.'], [
            'data_percezione' => 'data di percezione',
            'spese_dal' => "data di pubblicazione dell'elenco",
        ]);

        return ['accantonamento' => $dati['accantonamento'] ?? 0] + $dati;
    }
}
