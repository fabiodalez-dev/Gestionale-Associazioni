<?php

namespace App\Services\SpaziRisorse;

use App\Models\Attrezzatura;
use App\Services\Stampa\FoglioEtichette;
use App\Services\Tessere\TesseraQrService;
use App\Support\OraItaliana;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\Response;

/**
 * Etichette adesive delle attrezzature (issue #65): un'etichetta per
 * attrezzatura (per record, non per pezzo: il codice identifica il record,
 * la quantità resta nella scheda) con nome, codice inventario in chiaro,
 * codice a barre Code 128 per i lettori USB e QR con l'URL della scheda.
 *
 * pagine() è puro (solo calcolo della disposizione) e quindi testabile;
 * render() produce il PDF con dompdf, sul modello di
 * StampaMassivaTessereService.
 */
class EtichetteAttrezzatureService
{
    public function __construct(
        private readonly CodiceAttrezzatura $codici,
        private readonly TesseraQrService $qr,
    ) {}

    /**
     * Celle delle etichette divise per foglio, con la posizione in mm.
     *
     * @param  Collection<int, Attrezzatura>  $attrezzature
     * @return list<list<array{x: float, y: float, attrezzatura: Attrezzatura}>>
     */
    public function pagine(Collection $attrezzature, FoglioEtichette $foglio): array
    {
        $pagine = [];
        foreach ($attrezzature->values() as $indice => $attrezzatura) {
            $pagine[intdiv($indice, $foglio->perFoglio())][] = $foglio->posizione($indice) + ['attrezzatura' => $attrezzatura];
        }

        return array_values($pagine);
    }

    /**
     * @param  Collection<int, Attrezzatura>  $attrezzature
     */
    public function render(Collection $attrezzature, FoglioEtichette $foglio): Response
    {
        $pagine = array_map(fn (array $celle) => array_map(function (array $cella): array {
            /** @var Attrezzatura $attrezzatura */
            $attrezzatura = $cella['attrezzatura'];
            $codice = (string) $attrezzatura->codice_inventario;

            return $cella + [
                'codice' => $codice,
                'barcode' => $codice !== '' && preg_match('/^[\x20-\x7E]+$/', $codice) === 1,
                'qrSvg' => $this->qr->generateSvg($this->codici->urlQr($attrezzatura), 2),
            ];
        }, $celle), $this->pagine($attrezzature, $foglio));

        return Pdf::loadView('spazi-risorse.attrezzature.etichette-pdf', [
            'pagine' => $pagine,
            'foglio' => $foglio,
        ])
            ->setPaper('a4', 'portrait')
            ->setOption('isRemoteEnabled', false)
            ->setOption('defaultFont', 'DejaVu Sans')
            ->stream('etichette-attrezzature-'.OraItaliana::adesso()->format('Ymd_His').'.pdf');
    }
}
