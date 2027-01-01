<?php

namespace App\Http\Controllers\Soci;

use App\Http\Controllers\Controller;
use App\Models\EstrattoContoRiga;
use App\Models\Evento;
use App\Models\Prenotazione;
use App\Models\Quota;
use App\Models\Socio;
use App\Services\Economia\EstrattoContoService;
use App\Services\Pagamenti\RicevutaService;
use App\Services\RegistroAttivita\Annota;
use App\Support\CellaSicura;
use App\Support\OraItaliana;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Estratto conto del socio nella scheda socio (issue #61): storno manuale di
 * una riga, export CSV e ricevuta delle prenotazioni pagate degli eventi.
 * La scheda stessa è il partial soci.partials.estratto-conto.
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

    /**
     * Ricevuta numerata di una prenotazione pagata (stessa serie delle quote),
     * emessa al primo download. La prenotazione si cerca con gli scope di
     * tenant e sede: chi non vede l'evento riceve 404. Emettere la ricevuta
     * consuma un numero della serie fiscale e mostra i dati dell'intestatario:
     * serve anche il permesso di vedere le quote, come per le ricevute delle
     * quote.
     */
    public function ricevutaPrenotazione(Request $request, string $prenotazione, RicevutaService $ricevute): Response|RedirectResponse
    {
        $record = Prenotazione::query()->findOrFail($prenotazione);
        $evento = Evento::query()->withTrashed()->findOrFail($record->evento_id);
        $this->authorize('view', $evento);
        $this->authorize('viewAny', Quota::class);

        $ricevuta = $ricevute->emettiPerPrenotazione($record, $request->filled('pagamento') ? $request->string('pagamento')->toString() : null);

        if ($ricevuta === null) {
            return back()->with('error', 'La ricevuta è disponibile solo per le prenotazioni pagate.');
        }

        return response($ricevute->pdfContent($ricevuta), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$ricevute->nomeFile($ricevuta).'"',
        ]);
    }

    public function export(Socio $socio): StreamedResponse
    {
        $this->authorize('view', $socio);
        $this->authorize('viewAny', Quota::class);

        Annota::esportazione($socio, 'Estratto conto');

        return self::csv($this->estrattoConto->righe($socio), $socio);
    }

    /**
     * CSV dell'estratto conto, condiviso con l'area soci.
     *
     * @param  iterable<EstrattoContoRiga>  $righe
     */
    public static function csv(iterable $righe, Socio $socio): StreamedResponse
    {
        $nome = 'estratto-conto-'.($socio->numero_socio ?: $socio->id).'-'.OraItaliana::adesso()->format('Ymd').'.csv';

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
