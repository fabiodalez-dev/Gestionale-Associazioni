<?php

namespace App\Services\Rinnovi;

use App\Models\Associazione;
use App\Models\Tessera;
use App\Services\Struttura\LogoAssociazione;
use App\Services\Tessere\FormatoStampaTessera;
use App\Services\Tessere\TesseraPdfRenderer;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\Response;

/**
 * Stampa massiva tessere (f.4 del piano Vita sociale): un unico PDF
 * multi-tessera per la stampa in blocco. Il formato (issue #47) sceglie
 * il layout: A4 con una tessera per pagina (default, quello storico),
 * card CR80 una per pagina, oppure A4 con 10 biglietti per foglio.
 *
 * Riusa TesseraPdfRenderer::datiCard (testo template con placeholder
 * risolti, QR di verifica, foto).
 */
class StampaMassivaTessereService
{
    public function __construct(
        private readonly TesseraPdfRenderer $renderer,
    ) {}

    /**
     * Risposta HTTP con il PDF multi-tessera inline.
     *
     * @param  Collection<int, Tessera>  $tessere
     */
    public function render(Associazione $associazione, Collection $tessere, FormatoStampaTessera $formato = FormatoStampaTessera::A4): Response
    {
        $conImmaginiCard = $formato !== FormatoStampaTessera::A4;
        $pagine = $tessere->map(fn (Tessera $tessera) => $this->renderer->datiCard($tessera, $associazione, $conImmaginiCard));

        $pdf = Pdf::loadView($formato->vistaMassiva(), [
            'associazione' => $associazione,
            'pagine' => $pagine,
            'layout' => $formato->layout(),
            'logoImg' => app(LogoAssociazione::class)->imgPdf($associazione, $formato->stileLogo()),
            'dataOggi' => now()->format('d/m/Y'),
        ])
            ->setPaper($formato->carta(), $formato->orientamento())
            ->setOption('isRemoteEnabled', false)
            ->setOption('defaultFont', 'DejaVu Sans');

        return $pdf->stream('tessere_'.now()->format('Ymd_His').'.pdf');
    }
}
