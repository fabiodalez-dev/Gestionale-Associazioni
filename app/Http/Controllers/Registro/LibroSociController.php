<?php

namespace App\Http\Controllers\Registro;

use App\Exports\LibroSociExport;
use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\RegistroArchiviato;
use App\Models\Socio;
use App\Services\Pdf\PdfABlocchi;
use App\Services\Registro\CampiLibroSoci;
use App\Services\Registro\LibroSociService;
use App\Services\Registro\RegistriArchiviati;
use App\Services\RegistroAttivita\Annota;
use App\Support\OraItaliana;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Libro soci ufficiale (f.13 del piano vita sociale): vista read-only del
 * registro cronologico per anno (numero progressivo di iscrizione, dati
 * anagrafici, ammissione con delibera, cessazione) + export PDF intestato
 * ed Excel, con i campi da scegliere (#207). Autorizzazione: SocioPolicy::viewAny (soci.view).
 */
class LibroSociController extends Controller
{
    use AuthorizesRequests;

    /** Righe del libro per ogni PDF (un blocco = un file della ZIP). */
    public const PDF_BLOCCO = 150;

    public function __construct(private readonly LibroSociService $libro) {}

    public function index(Request $request): View
    {
        $this->authorize('viewAny', Socio::class);

        $anno = $this->annoFiltro($request);
        $righe = $this->libro->righe($anno);

        return view('registro.libro-soci.index', [
            'righe' => $righe,
            'perAnno' => collect($righe)->groupBy('anno')->sortKeysDesc(),
            'anno' => $anno,
            'anni' => $this->libro->anni(),
            'archiviati' => app(RegistriArchiviati::class)->riquadro($request->user(), RegistroArchiviato::LIBRO_SOCI),
        ]);
    }

    /**
     * Export PDF intestato (f.13), a blocchi di PDF_BLOCCO righe (#58): un
     * solo blocco risponde con il PDF, più blocchi con uno ZIP di parti.
     */
    public function pdf(Request $request, PdfABlocchi $pdf): Response
    {
        $this->authorize('viewAny', Socio::class);

        $anno = $this->annoFiltro($request);
        $campi = CampiLibroSoci::daRichiesta($request);
        $totaliPerAnno = $this->libro->totaliPerAnno($anno);
        $totaleParti = max(1, (int) ceil(array_sum($totaliPerAnno) / self::PDF_BLOCCO));

        $comuni = [
            'anno' => $anno,
            'campi' => $campi,
            'associazione' => Associazione::query()->find(session('associazione_id')),
            'totaliPerAnno' => $totaliPerAnno,
            'totaleParti' => $totaleParti,
            'generatoIl' => OraItaliana::adesso()->format('d/m/Y H:i'),
        ];

        $blocchi = function () use ($anno, $comuni) {
            $annoPrecedente = null;
            $parte = 0;

            foreach ($this->libro->righeLazy($anno)->chunk(self::PDF_BLOCCO) as $righe) {
                $righe = $righe->values()->all();

                yield $comuni + ['righe' => $righe, 'parte' => ++$parte, 'annoPrecedente' => $annoPrecedente];

                $annoPrecedente = end($righe)['anno'];
            }

            // Libro vuoto: un PDF con il solo avviso
            if ($parte === 0) {
                yield $comuni + ['righe' => [], 'parte' => 1, 'annoPrecedente' => null];
            }
        };

        Annota::esportazione(Socio::class, trim("Libro soci {$anno}").' (PDF)', array_sum($totaliPerAnno));

        return $pdf->rispondi(
            $blocchi(),
            'registro.libro-soci.pdf',
            $this->nomeFile($campi->estratto(pdf: true), $anno),
            ['paper' => 'a4', 'orientation' => 'landscape'],
        );
    }

    /**
     * Export Excel (f.13).
     */
    public function excel(Request $request): BinaryFileResponse
    {
        $this->authorize('viewAny', Socio::class);

        $anno = $this->annoFiltro($request);
        $campi = CampiLibroSoci::daRichiesta($request);

        $righe = $this->libro->righe($anno);
        Annota::esportazione(Socio::class, trim("Libro soci {$anno}").' (Excel)', count($righe));

        return Excel::download(
            new LibroSociExport($righe, $campi),
            $this->nomeFile($campi->estratto(), $anno).'.xlsx'
        );
    }

    private function nomeFile(bool $estratto, ?int $anno): string
    {
        return 'libro-soci'.($estratto ? '-estratto' : '').($anno !== null ? '-'.$anno : '').'-'.OraItaliana::adesso()->format('Ymd');
    }

    private function annoFiltro(Request $request): ?int
    {
        $anno = $request->query('anno');

        return is_numeric($anno) ? (int) $anno : null;
    }
}
