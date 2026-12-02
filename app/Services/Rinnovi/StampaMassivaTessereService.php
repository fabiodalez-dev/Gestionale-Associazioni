<?php

namespace App\Services\Rinnovi;

use App\Models\Associazione;
use App\Models\Tessera;
use App\Services\Pdf\PdfABlocchi;
use App\Services\Struttura\LogoAssociazione;
use App\Services\Tessere\TesseraPdfRenderer;
use App\Services\Tessere\TesseraQrService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\Response;

/**
 * Stampa massiva tessere (f.4 del piano Vita sociale): PDF multi-tessera
 * (una tessera per pagina, stesso layout A4 del PDF singolo) per la stampa
 * in blocco.
 *
 * A blocchi (#58): le tessere si leggono TESSERE_PER_BLOCCO alla volta,
 * con il socio e le sue relazioni precaricati per blocco (niente query per
 * tessera); i dati delle pagine si costruiscono dentro il blocco e ogni
 * blocco diventa un PDF (PdfABlocchi). Fino a un blocco si riceve il PDF,
 * oltre uno ZIP di parti.
 *
 * Riusa TesseraPdfRenderer (testo template con placeholder risolti)
 * e TesseraQrService per i QR di verifica.
 */
class StampaMassivaTessereService
{
    /** Tessere per PDF: un blocco = un file della ZIP. */
    public const TESSERE_PER_BLOCCO = 100;

    public function __construct(
        private readonly TesseraPdfRenderer $renderer,
        private readonly TesseraQrService $qr,
        private readonly PdfABlocchi $pdf,
    ) {}

    /**
     * Risposta HTTP con il PDF (inline) o lo ZIP delle parti.
     *
     * @param  Builder<Tessera>  $tessere  query ordinata delle tessere da stampare
     */
    public function render(Associazione $associazione, Builder $tessere): Response
    {
        $logoImg = $this->logoImg($associazione);
        $dataOggi = now()->format('d/m/Y');

        $query = $tessere->with([
            'socio' => fn ($q) => $q->withoutGlobalScopes()->with(['tipoSocio', 'categoriaSocio']),
        ]);

        $blocchi = function () use ($query, $associazione, $logoImg, $dataOggi) {
            foreach ($query->lazy(self::TESSERE_PER_BLOCCO)->chunk(self::TESSERE_PER_BLOCCO) as $blocco) {
                yield [
                    'associazione' => $associazione,
                    'pagine' => $this->pagine($associazione, $blocco->collect()),
                    'logoImg' => $logoImg,
                    'dataOggi' => $dataOggi,
                ];
            }
        };

        return $this->pdf->rispondi(
            $blocchi(),
            'rinnovi.stampa-massiva-pdf',
            'tessere_'.now()->format('Ymd_His'),
            ['paper' => 'a4', 'orientation' => 'portrait'],
            inline: true,
        );
    }

    /**
     * Un blocco della stampa in coda (#58): le tessere indicate, nell'ordine
     * dato, in un PDF scritto in $percorso. Le tessere si cercano solo
     * nell'associazione indicata: il job gira senza utente né sessione.
     *
     * @param  list<string>  $ids
     */
    public function renderizzaBlocco(Associazione $associazione, array $ids, string $percorso): void
    {
        $tessere = Tessera::query()->withoutGlobalScopes()
            ->where('associazione_id', $associazione->id)
            ->whereIn('id', $ids)
            ->with(['socio' => fn ($q) => $q->withoutGlobalScopes()->with(['tipoSocio', 'categoriaSocio'])])
            ->get()
            ->sortBy(fn (Tessera $tessera) => array_search($tessera->id, $ids, true))
            ->filter(fn (Tessera $tessera) => $tessera->socio !== null);

        $this->pdf->renderizzaBlocco('rinnovi.stampa-massiva-pdf', [
            'associazione' => $associazione,
            'pagine' => $this->pagine($associazione, $tessere),
            'logoImg' => $this->logoImg($associazione),
            'dataOggi' => now()->format('d/m/Y'),
        ], $percorso, ['paper' => 'a4', 'orientation' => 'portrait']);
    }

    /**
     * Dati delle pagine di un blocco di tessere (socio già precaricato).
     *
     * @param  Collection<int, Tessera>  $tessere
     * @return list<array<string, mixed>>
     */
    private function pagine(Associazione $associazione, Collection $tessere): array
    {
        return $tessere->values()->map(function (Tessera $tessera) use ($associazione) {
            $socio = $tessera->socio;

            $qrUrl = $this->qr->urlPerStampa($tessera);
            $qrSvg = $this->qr->generateSvg($qrUrl, 3);

            $costo = $socio->tipoSocio->costo_tessera ?? $associazione->costo_tessera;

            return [
                'tessera' => $tessera,
                'socio' => $socio,
                'qrSvg' => $qrSvg,
                'costoStr' => $costo !== null ? '€ '.number_format((float) $costo, 2, ',', '.') : '',
                'testoTessera' => $this->renderer->testoTessera($tessera, $socio, $associazione, $qrSvg, $qrUrl),
                'validoFinoAl' => $tessera->data_scadenza->format('d/m/Y'),
            ];
        })->values()->all();
    }

    /** Tag <img> del logo per dompdf (LogoAssociazione). */
    private function logoImg(Associazione $associazione): string
    {
        return app(LogoAssociazione::class)->imgPdf($associazione);
    }
}
