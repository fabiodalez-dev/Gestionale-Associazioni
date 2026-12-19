<?php

namespace App\Http\Controllers\Economia;

use App\Http\Controllers\Controller;
use App\Models\Movimento;
use App\Services\Economia\RiepilogoIva;
use App\Support\CellaSicura;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Attività istituzionali e commerciali (#114): riepilogo per periodo
 * (predefinito l'anno in corso) con entrate e uscite divise per natura,
 * imponibile e IVA per aliquota ed export CSV. Permessi della prima nota.
 */
class RiepilogoIvaController extends Controller
{
    use AuthorizesRequests;

    public function index(Request $request): View
    {
        $this->authorize('viewAny', Movimento::class);

        $riepilogo = $this->riepilogo($request);

        return view('economia.riepilogo-iva.index', [
            'riepilogo' => $riepilogo,
            'totali' => $riepilogo->totaliPerNatura(),
            'perAliquota' => collect($riepilogo->perAliquota()),
            'saldoIva' => $riepilogo->saldoIva(),
        ]);
    }

    public function esportaCsv(Request $request): StreamedResponse
    {
        $this->authorize('viewAny', Movimento::class);

        $riepilogo = $this->riepilogo($request);
        $importo = fn (mixed $valore) => $valore === null ? '' : number_format((float) $valore, 2, ',', '');

        return response()->streamDownload(function () use ($riepilogo, $importo) {
            $out = fopen('php://output', 'w');
            // BOM UTF-8 per compatibilità Excel
            fwrite($out, "\xEF\xBB\xBF");
            // escape '': la barra inversa non è un carattere speciale nel CSV
            // standard e l'escape proprietario di fputcsv sposta i confini delle celle
            $riga = fn (array $celle) => fputcsv($out, CellaSicura::riga($celle), separator: ';', escape: '');

            $riga(['Riepilogo attività istituzionali e commerciali', 'dal '.$riepilogo->dal->format('d/m/Y'), 'al '.$riepilogo->al->format('d/m/Y')]);
            $riga([]);
            $riga(['Totali', 'Istituzionale', 'Commerciale', 'Totale']);
            foreach ($riepilogo->totaliPerNatura() as $tipo => $totale) {
                $riga([ucfirst($tipo), $importo($totale['istituzionale']), $importo($totale['commerciale']), $importo($totale['totale'])]);
            }

            $riga([]);
            $riga(['Commerciali per aliquota', 'Trattamento IVA', 'Movimenti', 'Lordo', 'Imponibile', 'IVA', 'IVA detraibile']);
            foreach ($riepilogo->perAliquota() as $gruppo) {
                $riga([
                    $gruppo['tipo'] === Movimento::TIPO_USCITA ? 'Acquisti' : 'Vendite',
                    $gruppo['trattamento'],
                    $gruppo['numero'],
                    $importo($gruppo['lordo']),
                    $importo($gruppo['imponibile']),
                    $importo($gruppo['iva']),
                    $gruppo['tipo'] === Movimento::TIPO_USCITA ? $importo($gruppo['iva_detraibile']) : '',
                ]);
            }

            $saldo = $riepilogo->saldoIva();
            $riga([]);
            $riga(['IVA a debito sulle vendite', $importo($saldo['iva_vendite'])]);
            $riga(['IVA sugli acquisti', $importo($saldo['iva_acquisti'])]);
            $riga(['IVA detraibile', $importo($saldo['iva_detraibile'])]);
            $riga(['IVA indetraibile', $importo($saldo['iva_indetraibile'])]);
            $riga(['Saldo (a debito se positivo)', $importo($saldo['saldo'])]);

            $riga([]);
            $riga(['Data', 'Tipo', 'Categoria', 'Descrizione', 'Natura', 'Trattamento IVA', 'Lordo', 'Imponibile', 'IVA', 'IVA detraibile']);
            foreach ($riepilogo->movimenti() as $movimento) {
                $riga([
                    $movimento->data->format('d/m/Y'),
                    ucfirst((string) $movimento->tipo),
                    (string) ($movimento->categoria->nome ?? ''),
                    (string) $movimento->descrizione,
                    RiepilogoIva::etichettaNatura($movimento->natura),
                    $movimento->isCommerciale() ? $movimento->etichettaIva() : '',
                    $importo($movimento->importo),
                    $importo($movimento->imponibile),
                    $importo($movimento->iva),
                    $importo($movimento->iva_detraibile),
                ]);
            }

            fclose($out);
        }, 'attivita-commerciali-iva-'.$riepilogo->dal->toDateString().'-'.$riepilogo->al->toDateString().'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    private function riepilogo(Request $request): RiepilogoIva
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

        return new RiepilogoIva($dal, $al);
    }
}
