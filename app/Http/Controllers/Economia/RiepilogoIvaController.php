<?php

namespace App\Http\Controllers\Economia;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\Movimento;
use App\Services\Economia\RiepilogoIva;
use App\Services\RegistroAttivita\Annota;
use App\Support\CellaSicura;
use App\Support\OraItaliana;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Riepilogo IVA della prima nota (modalità ASD/SSD, issue #83): periodo a
 * scelta (predefinito l'anno in corso), saldo per mese o trimestre e
 * imponibile e imposta per aliquota. Permessi della prima nota.
 */
class RiepilogoIvaController extends Controller
{
    use AuthorizesRequests;

    public function index(Request $request): View
    {
        $this->authorize('viewAny', Movimento::class);

        $associazione = Associazione::query()->findOrFail((string) session('associazione_id'));
        $riepilogo = $this->riepilogo($request);
        $per = $this->per($request);

        return view('economia.riepilogo-iva.index', [
            'riepilogo' => $riepilogo,
            'ivaApplicabile' => $associazione->ivaApplicabile(),
            'per' => $per,
            'saldo' => $riepilogo->saldo(),
            'perPeriodo' => $riepilogo->perPeriodo($per),
            'perAliquota' => collect($riepilogo->perAliquota()),
            'senzaIva' => $riepilogo->commercialiSenzaIva(),
        ]);
    }

    /**
     * Lo stesso riepilogo in CSV per il consulente: saldo, periodi, aliquote e
     * i movimenti da cui vengono i numeri.
     */
    public function export(Request $request): StreamedResponse
    {
        $this->authorize('viewAny', Movimento::class);

        $riepilogo = $this->riepilogo($request);
        $per = $this->per($request);
        $movimenti = $riepilogo->conIva();
        Annota::esportazione(Movimento::class, 'Riepilogo IVA', $movimenti->count());

        return response()->streamDownload(function () use ($riepilogo, $per, $movimenti): void {
            $file = fopen('php://output', 'w');
            if ($file === false) {
                return;
            }
            $euro = fn (mixed $valore): string => number_format((float) $valore, 2, ',', '');
            $riga = fn (array $celle) => fputcsv($file, CellaSicura::riga($celle), ';', '"', '');
            fwrite($file, "\xEF\xBB\xBF");

            $saldo = $riepilogo->saldo();
            $riga(['Riepilogo IVA', 'dal '.$riepilogo->dal->format('d/m/Y'), 'al '.$riepilogo->al->format('d/m/Y')]);
            // Il file circola senza la pagina: l'avviso sul regime va con i numeri
            $riga(['Nota', 'Riepilogo di controllo, da far verificare al consulente. Il saldo presuppone il regime IVA ordinario: con il regime forfettario della legge 398/1991 non vale.']);
            $riga(['IVA sulle vendite', $euro($saldo['iva_vendite'])]);
            $riga(['IVA sugli acquisti', $euro($saldo['iva_acquisti'])]);
            $riga(['di cui detraibile', $euro($saldo['iva_detraibile'])]);
            $riga(['di cui indetraibile', $euro($saldo['iva_indetraibile'])]);
            $riga(['Saldo (positivo = a debito)', $euro($saldo['saldo'])]);
            $riga(['Movimenti commerciali senza IVA, esclusi', $riepilogo->commercialiSenzaIva()]);

            $riga([]);
            $riga([$per === RiepilogoIva::PER_MESE ? 'Mese' : 'Trimestre', 'IVA vendite', 'IVA acquisti', 'di cui detraibile', 'Saldo']);
            foreach ($riepilogo->perPeriodo($per) as $r) {
                $riga([$r['etichetta'], $euro($r['iva_vendite']), $euro($r['iva_acquisti']), $euro($r['iva_detraibile']), $euro($r['saldo'])]);
            }

            $riga([]);
            $riga(['Vendite o acquisti', 'Trattamento IVA', 'Movimenti', 'Lordo', 'Imponibile', 'IVA', 'IVA detraibile']);
            foreach ($riepilogo->perAliquota() as $r) {
                $acquisti = $r['tipo'] === Movimento::TIPO_USCITA;
                $riga([$acquisti ? 'Acquisti' : 'Vendite', $r['trattamento'], $r['numero'], $euro($r['lordo']), $euro($r['imponibile']), $euro($r['imposta']), $acquisti ? $euro($r['imposta_detraibile']) : '']);
            }

            $riga([]);
            $riga(['Data', 'Tipo', 'Categoria', 'Descrizione', 'Trattamento IVA', 'Lordo', 'Imponibile', 'IVA', 'IVA detraibile']);
            foreach ($movimenti as $m) {
                $riga([
                    $m->data->format('d/m/Y'), ucfirst((string) $m->tipo), $m->categoria->nome ?? '', $m->descrizione, $m->etichettaIva(),
                    $euro($m->importo), $euro($m->imponibile), $euro($m->imposta), $m->tipo === Movimento::TIPO_USCITA ? $euro($m->imposta_detraibile) : '',
                ]);
            }
            fclose($file);
        }, "riepilogo-iva-{$riepilogo->dal->toDateString()}-{$riepilogo->al->toDateString()}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function per(Request $request): string
    {
        return $request->query('per') === RiepilogoIva::PER_MESE ? RiepilogoIva::PER_MESE : RiepilogoIva::PER_TRIMESTRE;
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
            return $data !== null && $data->format('Y-m-d') === $valore ? $data : null;
        };

        $dal = $data($request->query('dal')) ?? OraItaliana::oggi()->startOfYear();
        $al = $data($request->query('al')) ?? OraItaliana::oggi()->endOfYear()->startOfDay();

        // Periodo rovesciato o oltre cinque anni: l'anno in corso
        if ($al->lt($dal) || $dal->diffInYears($al) > 5) {
            [$dal, $al] = [OraItaliana::oggi()->startOfYear(), OraItaliana::oggi()->endOfYear()->startOfDay()];
        }

        return new RiepilogoIva($dal, $al);
    }
}
