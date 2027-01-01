<?php

namespace App\Http\Controllers\Asd;

use App\Http\Controllers\Controller;
use App\Http\Requests\Asd\LiquidaCompensoRequest;
use App\Http\Requests\Asd\PagamentoCompensoRequest;
use App\Models\Associazione;
use App\Models\CompensoIstruttore;
use App\Models\Istruttore;
use App\Models\Utente;
use App\Services\Asd\CompensiService;
use App\Services\Asd\RiepilogoCompensi;
use App\Services\Economia\UscitaNonRegistrata;
use App\Services\RegistroAttivita\Annota;
use App\Support\CellaSicura;
use App\Support\OraItaliana;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Compensi degli istruttori (modalità ASD/SSD, issue #83, fase 4):
 * liquidazione del periodo, pagamento con uscita in prima nota, riepilogo
 * per anno solare con le soglie configurate ed export CSV.
 */
class CompensoController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly CompensiService $compensi,
        private readonly RiepilogoCompensi $riepilogo,
    ) {}

    /**
     * Riepilogo dell'anno solare per istruttore ed elenco dei compensi.
     */
    public function index(Request $request): View
    {
        $this->authorize('viewAny', CompensoIstruttore::class);

        $anno = $this->anno($request);
        $associazione = $this->associazione();

        return view('asd.istruttori.compensi', [
            'anno' => $anno,
            'anni' => $this->anniDisponibili($anno),
            'righe' => $this->riepilogo->anno($associazione->id, $anno, $associazione->asd()),
            // Soglie della riforma dello sport: non valgono per gli altri enti
            'soglie' => $associazione->asd()->attiva ? $associazione->asd()->compensi_soglie : [],
            'percentualeAvviso' => $associazione->asd()->compensi_percentuale_avviso,
            'compensi' => $this->compensiDellAnno($anno),
            'puoConfigurare' => $request->user()?->can('manageSettings', $associazione) ?? false,
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $this->authorize('viewAny', CompensoIstruttore::class);

        $anno = $this->anno($request);
        $compensi = $this->compensiDellAnno($anno);
        $recapiti = $request->user()?->vedeRecapiti() === true;

        Annota::esportazione(CompensoIstruttore::class, "Compensi degli istruttori {$anno}", count($compensi));

        return response()->streamDownload(function () use ($compensi, $recapiti): void {
            $out = fopen('php://output', 'w');
            // BOM UTF-8 per Excel. Escape vuoto: le virgolette si raddoppiano
            // sempre (RFC 4180), anche dopo un backslash nel valore
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, CellaSicura::riga(['Cognome', 'Nome', ...($recapiti ? ['Codice fiscale'] : []), 'Rapporto', 'Periodo dal', 'Periodo al', 'Ore', 'Importo ore', 'Base percentuale', 'Importo percentuale', 'Totale', 'Pagato il', 'Metodo']), ';', escape: '');

            foreach ($compensi as $compenso) {
                $istruttore = $compenso->istruttore;
                fputcsv($out, CellaSicura::riga([
                    $istruttore?->cognome,
                    $istruttore?->nome,
                    ...($recapiti ? [$istruttore?->codice_fiscale] : []),
                    $istruttore?->etichettaRapporto(),
                    $compenso->periodo_dal->format('d/m/Y'),
                    $compenso->periodo_al->format('d/m/Y'),
                    number_format((float) $compenso->ore_totali, 2, ',', ''),
                    number_format((float) $compenso->importo_ore, 2, ',', ''),
                    $compenso->base_percentuale !== null ? number_format((float) $compenso->base_percentuale, 2, ',', '') : '',
                    number_format((float) $compenso->importo_percentuale, 2, ',', ''),
                    number_format((float) $compenso->importo_totale, 2, ',', ''),
                    $compenso->data_pagamento?->format('d/m/Y'),
                    $compenso->etichettaMetodo(),
                ]), ';', escape: '');
            }

            fclose($out);
        }, 'compensi-istruttori-'.$anno.'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function store(LiquidaCompensoRequest $request, Istruttore $istruttore): RedirectResponse
    {
        $this->authorize('create', CompensoIstruttore::class);
        $this->authorize('view', $istruttore);

        $compenso = $this->compensi->liquida(
            $istruttore,
            Carbon::parse((string) $request->validated('periodo_dal')),
            Carbon::parse((string) $request->validated('periodo_al')),
            $request->validated('note'),
        );

        return redirect()->route('compensi-istruttori.show', $compenso)->with('success', 'Compenso liquidato: € '.number_format((float) $compenso->importo_totale, 2, ',', '.').'.');
    }

    public function show(CompensoIstruttore $compenso): View
    {
        $this->authorize('view', $compenso);

        return view('asd.istruttori.compenso', [
            'compenso' => $compenso->load([
                'istruttore' => fn ($q) => $q->withTrashed(),
                'ore' => fn ($q) => $q->orderBy('data'),
                'ore.corso' => fn ($q) => $q->withTrashed()->select('id', 'nome'),
                'movimento',
            ]),
        ]);
    }

    public function paga(PagamentoCompensoRequest $request, CompensoIstruttore $compenso): RedirectResponse
    {
        $this->authorize('update', $compenso);

        try {
            $movimento = $this->compensi->registraPagamento(
                $compenso,
                Carbon::parse((string) $request->validated('data_pagamento')),
                $request->validated('metodo'),
                $this->operatore(),
            );
        } catch (UscitaNonRegistrata $e) {
            report($e);

            // Pagamento e uscita tornano indietro insieme: il compenso resta da pagare
            return redirect()->route('compensi-istruttori.show', $compenso)
                ->with('error', 'Pagamento non registrato: non è stato possibile salvare l\'uscita in prima nota. Riprova.');
        }

        return redirect()->route('compensi-istruttori.show', $compenso)->with('success', $movimento !== null
            ? 'Pagamento registrato, con l\'uscita in prima nota.'
            : 'Pagamento registrato.');
    }

    public function annullaPagamento(CompensoIstruttore $compenso): RedirectResponse
    {
        $this->authorize('update', $compenso);

        $this->compensi->annullaPagamento($compenso);

        return redirect()->route('compensi-istruttori.show', $compenso)->with('success', 'Pagamento annullato: l\'uscita in prima nota è stata eliminata.');
    }

    public function destroy(CompensoIstruttore $compenso): RedirectResponse
    {
        $this->authorize('delete', $compenso);

        $istruttore = Istruttore::query()->find($compenso->istruttore_id);
        $this->compensi->elimina($compenso);

        return ($istruttore !== null
            ? redirect()->route('istruttori.show', $istruttore)
            : redirect()->route('compensi-istruttori.index'))
            ->with('success', 'Compenso eliminato: le sue ore tornano da liquidare.');
    }

    /**
     * Compensi pagati nell'anno o, se non pagati, con fine periodo nell'anno.
     *
     * @return Collection<int, CompensoIstruttore>
     */
    private function compensiDellAnno(int $anno): Collection
    {
        return CompensoIstruttore::query()
            ->with(['istruttore' => fn ($q) => $q->withTrashed()])
            ->where(function ($q) use ($anno): void {
                $q->where(fn ($w) => $w->whereDate('data_pagamento', '>=', "{$anno}-01-01")->whereDate('data_pagamento', '<=', "{$anno}-12-31"))
                    ->orWhere(fn ($w) => $w->whereNull('data_pagamento')
                        ->whereDate('periodo_al', '>=', "{$anno}-01-01")
                        ->whereDate('periodo_al', '<=', "{$anno}-12-31"));
            })
            ->orderByDesc('periodo_al')
            ->get();
    }

    private function anno(Request $request): int
    {
        $anno = $request->query('anno');

        return is_numeric($anno) && (int) $anno >= 2000 && (int) $anno <= 2100 ? (int) $anno : (int) OraItaliana::oggi()->year;
    }

    /**
     * @return list<int>
     */
    private function anniDisponibili(int $anno): array
    {
        $anni = range((int) OraItaliana::oggi()->year + 1, (int) OraItaliana::oggi()->year - 5);
        if (! in_array($anno, $anni, true)) {
            $anni[] = $anno;
            rsort($anni);
        }

        return $anni;
    }

    private function associazione(): Associazione
    {
        return Associazione::query()->findOrFail(session('associazione_id'));
    }

    private function operatore(): ?Utente
    {
        $utente = auth()->user();

        return $utente instanceof Utente ? $utente : null;
    }
}
