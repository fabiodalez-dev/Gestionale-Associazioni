<?php

namespace App\Http\Controllers\Istruttori;

use App\Http\Controllers\Controller;
use App\Http\Requests\Istruttori\SoglieCompensiRequest;
use App\Models\Associazione;
use App\Models\Istruttore;
use App\Services\Istruttori\RiepilogoCompensi;
use App\Settings\CompensiIstruttoriSettings;
use App\Support\CellaSicura;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Riepilogo dei compensi degli istruttori (#103): ore e compensi per
 * istruttore in un periodo (predefinito l'anno in corso), avvisi sulle
 * soglie annue, export CSV e modifica delle soglie.
 */
class RiepilogoCompensiController extends Controller
{
    use AuthorizesRequests;

    public function index(Request $request): View
    {
        $this->authorize('viewAny', Istruttore::class);

        $impostazioni = $this->impostazioni();
        $riepilogo = $this->riepilogo($request, $impostazioni);
        $righe = $riepilogo->righe();

        return view('istruttori.riepilogo', [
            'riepilogo' => $riepilogo,
            'righe' => $righe,
            'totaleOre' => round((float) $righe->sum('ore'), 2),
            'totaleCompenso' => round((float) $righe->sum('compenso'), 2),
            'impostazioni' => $impostazioni,
        ]);
    }

    public function esportaCsv(Request $request): StreamedResponse
    {
        $this->authorize('viewAny', Istruttore::class);

        $riepilogo = $this->riepilogo($request, $this->impostazioni());
        $righe = $riepilogo->righe();
        $importo = fn (float $valore) => number_format($valore, 2, ',', '');

        return response()->streamDownload(function () use ($riepilogo, $righe, $importo) {
            $out = fopen('php://output', 'w');
            // BOM UTF-8 per compatibilità Excel
            fwrite($out, "\xEF\xBB\xBF");
            // escape '': la barra inversa non è un carattere speciale nel CSV
            // standard e l'escape proprietario di fputcsv sposta i confini delle celle
            fputcsv($out, CellaSicura::riga([
                'Cognome', 'Nome', 'Codice fiscale', 'Qualifica', 'Disciplina',
                'Ore nel periodo', 'Compenso nel periodo', 'Totale anno '.$riepilogo->anno, 'Avvisi soglie',
            ]), separator: ';', escape: '');

            foreach ($righe as $riga) {
                $istruttore = $riga['istruttore'];
                fputcsv($out, CellaSicura::riga([
                    $istruttore->cognome,
                    $istruttore->nome,
                    (string) $istruttore->codice_fiscale,
                    (string) $istruttore->qualifica,
                    (string) $istruttore->disciplina,
                    $importo($riga['ore']),
                    $importo($riga['compenso']),
                    $importo($riga['totale_anno']),
                    collect($riga['avvisi'])
                        ->map(fn (array $a) => ($a['stato'] === 'oltre' ? 'Oltre ' : 'Vicino a ').mb_strtolower($a['etichetta']))
                        ->join(', '),
                ]), separator: ';', escape: '');
            }

            fclose($out);
        }, 'compensi-istruttori-'.$riepilogo->dal->toDateString().'-'.$riepilogo->al->toDateString().'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function aggiornaSoglie(SoglieCompensiRequest $request): RedirectResponse
    {
        $this->authorize('gestisciSoglie', Istruttore::class);

        $this->impostazioni()->aggiorna($request->validated());

        return redirect()
            ->route('istruttori.riepilogo', $request->only('dal', 'al'))
            ->with('success', 'Soglie dei compensi aggiornate.');
    }

    private function riepilogo(Request $request, CompensiIstruttoriSettings $impostazioni): RiepilogoCompensi
    {
        ['dal' => $dal, 'al' => $al] = $this->periodo($request);

        return new RiepilogoCompensi($dal, $al, $impostazioni);
    }

    /**
     * Periodo dalla query string (Y-m-d), predefinito l'anno in corso.
     * Date non valide o invertite tornano al predefinito.
     *
     * @return array{dal: CarbonImmutable, al: CarbonImmutable}
     */
    private function periodo(Request $request): array
    {
        $data = function (mixed $valore): ?CarbonImmutable {
            if (! is_string($valore) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $valore) !== 1) {
                return null;
            }
            try {
                $data = CarbonImmutable::createFromFormat('!Y-m-d', $valore);
            } catch (\Throwable) {
                return null;
            }

            // Scarta le date che Carbon "aggiusta", come il 2026-02-30
            return $data?->format('Y-m-d') === $valore ? $data : null;
        };

        $dal = $data($request->query('dal')) ?? CarbonImmutable::now()->startOfYear()->startOfDay();
        $al = $data($request->query('al')) ?? CarbonImmutable::now()->endOfYear()->startOfDay();

        if ($al->lt($dal)) {
            [$dal, $al] = [CarbonImmutable::now()->startOfYear()->startOfDay(), CarbonImmutable::now()->endOfYear()->startOfDay()];
        }

        return ['dal' => $dal, 'al' => $al];
    }

    private function impostazioni(): CompensiIstruttoriSettings
    {
        return CompensiIstruttoriSettings::per(
            Associazione::query()->findOrFail(Istruttore::currentAssociazioneId())
        );
    }
}
