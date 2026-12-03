<?php

namespace App\Services\Rinnovi;

use App\Models\Associazione;
use App\Models\Socio;
use App\Models\Tessera;
use App\Services\Pdf\PdfABlocchi;
use App\Services\Struttura\LogoAssociazione;
use App\Services\Tessere\FormatoStampaTessera;
use App\Services\Tessere\TesseraPdfRenderer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\Response;

/**
 * Stampa massiva tessere (f.4 del piano Vita sociale): PDF multi-tessera
 * per la stampa in blocco. Il formato (issue #47) sceglie il layout: A4
 * con una tessera per pagina (default, quello storico), card CR80 una per
 * pagina, oppure A4 con 10 biglietti per foglio.
 *
 * A blocchi (#58): le tessere si leggono TESSERE_PER_BLOCCO alla volta,
 * con il socio e le sue relazioni precaricati per blocco (niente query per
 * tessera); i dati delle pagine si costruiscono dentro il blocco e ogni
 * blocco diventa un PDF (PdfABlocchi). Fino a un blocco si riceve il PDF,
 * oltre uno ZIP di parti. Lo stesso formato vale per la stampa in coda
 * (renderizzaBlocco).
 *
 * Riusa TesseraPdfRenderer::datiCard (testo template con placeholder
 * risolti, QR di verifica, foto).
 */
class StampaMassivaTessereService
{
    /**
     * Tessere per PDF: un blocco = un file della ZIP. Multiplo di
     * FormatoStampaTessera::A4_10_CARD_PER_PAGINA, così nel formato A4 da
     * 10 solo l'ultimo foglio dell'ultima parte resta incompleto.
     */
    public const TESSERE_PER_BLOCCO = 100;

    public function __construct(
        private readonly TesseraPdfRenderer $renderer,
        private readonly PdfABlocchi $pdf,
    ) {}

    /**
     * Risposta HTTP con il PDF (inline) o lo ZIP delle parti.
     *
     * @param  Builder<Tessera>  $tessere  query ordinata delle tessere da stampare
     */
    public function render(Associazione $associazione, Builder $tessere, FormatoStampaTessera $formato = FormatoStampaTessera::A4): Response
    {
        $comuni = $this->datiComuni($associazione, $formato);

        $query = $tessere->with([
            'socio' => fn ($q) => $q->withoutGlobalScopes()->with(['tipoSocio', 'categoriaSocio']),
        ]);

        $blocchi = function () use ($query, $associazione, $formato, $comuni) {
            foreach ($query->lazy(self::TESSERE_PER_BLOCCO)->chunk(self::TESSERE_PER_BLOCCO) as $blocco) {
                yield $comuni + ['pagine' => $this->pagine($associazione, $blocco->collect(), $formato)];
            }
        };

        return $this->pdf->rispondi(
            $blocchi(),
            $formato->vistaMassiva(),
            'tessere_'.now()->format('Ymd_His'),
            $this->opzioniCarta($formato),
            inline: true,
        );
    }

    /**
     * Un blocco della stampa in coda (#58): le tessere indicate, nell'ordine
     * dato, in un PDF scritto in $percorso, nel formato scelto alla
     * richiesta. Le tessere si cercano solo nell'associazione indicata: il
     * job gira senza utente né sessione.
     *
     * @param  list<string>  $ids
     */
    public function renderizzaBlocco(Associazione $associazione, array $ids, string $percorso, FormatoStampaTessera $formato = FormatoStampaTessera::A4): void
    {
        $tessere = Tessera::query()->withoutGlobalScopes()
            ->where('associazione_id', $associazione->id)
            ->whereIn('id', $ids)
            ->with(['socio' => fn ($q) => $q->withoutGlobalScopes()->with(['tipoSocio', 'categoriaSocio'])])
            ->get()
            ->sortBy(fn (Tessera $tessera) => array_search($tessera->id, $ids, true))
            ->filter(fn (Tessera $tessera) => $tessera->socio !== null);

        $this->pdf->renderizzaBlocco(
            $formato->vistaMassiva(),
            $this->datiComuni($associazione, $formato) + ['pagine' => $this->pagine($associazione, $tessere, $formato)],
            $percorso,
            $this->opzioniCarta($formato),
        );
    }

    /**
     * Dati delle pagine di un blocco di tessere (socio già precaricato):
     * TesseraPdfRenderer::datiCard per tutti i formati. L'A4 storico non
     * usa foto e QR in PNG, quindi non li carica.
     *
     * @param  Collection<int, Tessera>  $tessere
     * @return Collection<int, array{tessera: Tessera, socio: Socio, qrSvg: string, qrUri: string, costoStr: string, testoTessera: string, testoRidotto: string, fotoUri: string, validoFinoAl: string}>
     */
    private function pagine(Associazione $associazione, Collection $tessere, FormatoStampaTessera $formato): Collection
    {
        $conImmaginiCard = $formato !== FormatoStampaTessera::A4;

        return $tessere->values()
            ->map(fn (Tessera $tessera) => $this->renderer->datiCard($tessera, $associazione, $conImmaginiCard));
    }

    /**
     * Dati della vista uguali per tutti i blocchi.
     *
     * @return array<string, mixed>
     */
    private function datiComuni(Associazione $associazione, FormatoStampaTessera $formato): array
    {
        return [
            'associazione' => $associazione,
            'layout' => $formato->layout(),
            'logoImg' => app(LogoAssociazione::class)->imgPdf($associazione, $formato->stileLogo()),
            'dataOggi' => now()->format('d/m/Y'),
        ];
    }

    /**
     * Carta e orientamento per PdfABlocchi.
     *
     * @return array{paper: string|array{0: float|int, 1: float|int, 2: float|int, 3: float|int}, orientation: string}
     */
    private function opzioniCarta(FormatoStampaTessera $formato): array
    {
        return ['paper' => $formato->carta(), 'orientation' => $formato->orientamento()];
    }
}
