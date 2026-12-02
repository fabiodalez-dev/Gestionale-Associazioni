<?php

namespace App\Http\Controllers\Soci;

use App\Http\Controllers\Controller;
use App\Models\EstrattoContoRiga;
use App\Models\Quota;
use App\Models\Socio;
use App\Services\Economia\EstrattoContoService;
use App\Support\CellaSicura;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Estratto conto del socio nella scheda socio (issue #61): storno manuale di
 * una riga e export CSV. La scheda stessa è il partial
 * soci.partials.estratto-conto.
 */
class EstrattoContoController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private readonly EstrattoContoService $estrattoConto) {}

    public function storna(Request $request, Socio $socio, string $riga): RedirectResponse
    {
        $this->authorize('view', $socio);
        $this->authorize('update', new Quota);

        $dati = $request->validate(['motivo' => ['required', 'string', 'max:255']]);

        $record = EstrattoContoRiga::query()
            ->where('socio_id', $socio->id)
            ->findOrFail($riga);

        try {
            $this->estrattoConto->storna($record, $dati['motivo'], $request->user());
        } catch (InvalidArgumentException $e) {
            return redirect()->route('soci.show', ['socio' => $socio, 'tab' => 'estratto-conto'])->with('error', $e->getMessage());
        }

        return redirect()->route('soci.show', ['socio' => $socio, 'tab' => 'estratto-conto'])->with('success', 'Storno registrato.');
    }

    public function export(Socio $socio): StreamedResponse
    {
        $this->authorize('view', $socio);
        $this->authorize('viewAny', Quota::class);

        $righe = $this->estrattoConto->righe($socio);
        $nome = 'estratto-conto-'.($socio->numero_socio ?: $socio->id).'-'.now()->format('Ymd').'.csv';

        return response()->streamDownload(function () use ($righe): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // BOM: Excel apre correttamente gli accenti
            fputcsv($out, CellaSicura::riga(['Data', 'Tipo', 'Descrizione', 'Metodo', 'Addebito', 'Pagamento', 'Saldo']), ';');
            $saldo = 0.0;
            foreach ($righe as $riga) {
                $importo = (float) $riga->importo;
                $saldo += $importo;
                fputcsv($out, CellaSicura::riga([
                    $riga->data->format('d/m/Y'),
                    ucfirst($riga->tipo),
                    $riga->descrizione,
                    $riga->metodo,
                    $importo > 0 ? number_format($importo, 2, ',', '') : '',
                    $importo < 0 ? number_format(-$importo, 2, ',', '') : '',
                    number_format($saldo, 2, ',', ''),
                ]), ';');
            }
            fclose($out);
        }, $nome, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
