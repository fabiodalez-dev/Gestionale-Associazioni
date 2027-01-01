<?php

namespace App\Services\Tessere;

use App\Models\Associazione;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\TesseraTemplate;
use App\Services\Struttura\LogoAssociazione;
use App\Services\Tessere\Disegno\DisegnoTessera;
use App\Services\Tessere\Disegno\ImpaginaTessera;
use App\Services\Tessere\Disegno\SfondoTessera;
use App\Support\OraItaliana;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use WeakMap;

/**
 * Generazione del PDF tessera (riusa il layout A4 del legacy
 * pages/genera-tessera-pdf.php: header con logo, tabella dati + QR,
 * box testo template, firme, nota di validità).
 *
 * Le card (CR80 e A4 da 10) seguono il disegno del modello, se ce n'è uno in
 * uso (issue #209); altrimenti restano quelle classiche.
 *
 * @phpstan-import-type Disegno from DisegnoTessera
 *
 * @phpstan-type Lato array{colore: string, pezzi: list<array<string, string|float|bool>>}
 * @phpstan-type Card array{tessera: Tessera, socio: Socio, qrUri: string, costoStr: string, testoTessera: string, testoRidotto: string, fotoUri: string, validoFinoAl: string, disegno: array{fronte: Lato, retro: Lato|null}|null}
 */
class TesseraPdfRenderer
{
    /**
     * Disegni in uso per tipo di socio ('' = generico). Valgono finché vive
     * l'oggetto dell'associazione: un lotto li legge una volta sola, la
     * richiesta dopo li rilegge.
     *
     * @var WeakMap<Associazione, array<string, array{disegno: Disegno, sfondi: array<string, string>}>>
     */
    private WeakMap $disegni;

    /** @var WeakMap<Associazione, array{0: string|null}> */
    private WeakMap $loghi;

    public function __construct(
        private readonly TesseraQrService $qr,
        private readonly ImpaginaTessera $impagina,
        private readonly SfondoTessera $sfondo,
    ) {
        $this->disegni = new WeakMap;
        $this->loghi = new WeakMap;
    }

    /**
     * Risposta HTTP con il PDF inline (filename tessera_{numero_socio}.pdf,
     * se chi chiama non ne passa un altro).
     * Il formato sceglie vista e carta (issue #47); senza formato resta l'A4 storico.
     */
    public function render(Tessera $tessera, FormatoStampaTessera $formato = FormatoStampaTessera::A4, bool $scarica = false, ?string $nome = null): Response
    {
        /** @var Associazione $associazione */
        $associazione = $tessera->associazione()->firstOrFail();

        $card = $this->datiCard($tessera, $associazione, $formato !== FormatoStampaTessera::A4, $formato);
        $socio = $card['socio'];

        // Con una barra nel numero il nome del file darebbe errore 500
        $nome ??= 'tessera_'.(preg_replace('/[^A-Za-z0-9_-]/', '', (string) $socio->numero_socio) ?: 'socio').'.pdf';
        if ($formato !== FormatoStampaTessera::A4) {
            return $this->pdfCard($associazione, collect([$card]), $formato, $nome, $scarica);
        }

        $dati = [
            'tessera' => $tessera,
            'socio' => $socio,
            'associazione' => $associazione,
            'qrUri' => $card['qrUri'],
            'costoStr' => $card['costoStr'],
            'testoTessera' => $card['testoTessera'],
            'logoImg' => $this->logoImg($associazione),
            'fotoImg' => $this->fotoImg($socio),
            'dataOggi' => OraItaliana::oggi()->format('d/m/Y'),
            'validoFinoAl' => $card['validoFinoAl'],
        ];

        return $this->pdf($dati, $formato, $nome, $scarica);
    }

    /**
     * PDF delle card CR80 o A4 da 10, anche per l'anteprima dell'editor.
     *
     * @param  Collection<int, covariant array<string, mixed>>  $pagine
     */
    public function pdfCard(Associazione $associazione, Collection $pagine, FormatoStampaTessera $formato, string $nome, bool $scarica = false): Response
    {
        return $this->pdf([
            'associazione' => $associazione,
            'pagine' => $pagine,
            'layout' => $formato->layout(),
            'logoImg' => $this->logoImg($associazione, $formato),
            'dataOggi' => OraItaliana::oggi()->format('d/m/Y'),
        ], $formato, $nome, $scarica);
    }

    /** @param  array<string, mixed>  $dati */
    private function pdf(array $dati, FormatoStampaTessera $formato, string $nome, bool $scarica): Response
    {
        $pdf = Pdf::loadView($formato->vistaSingola(), $dati)
            ->setPaper($formato->carta(), $formato->orientamento())
            ->setOption('isRemoteEnabled', false)
            ->setOption('defaultFont', 'DejaVu Sans');

        return $scarica ? $pdf->download($nome) : $pdf->stream($nome);
    }

    /** C'è un disegno in uso per la tessera di questo socio? */
    public function haDisegno(Socio $socio, Associazione $associazione): bool
    {
        return $this->disegnoPer($socio, $associazione) !== null;
    }

    /** La tessera come la riceve il socio: con un disegno in uso quello, formato carta, altrimenti l'A4. */
    public function perIlSocio(Tessera $tessera): Response
    {
        return $this->render($tessera, $this->formatoPerIlSocio($tessera));
    }

    public function formatoPerIlSocio(Tessera $tessera): FormatoStampaTessera
    {
        return $tessera->socio !== null && $tessera->associazione !== null && $this->haDisegno($tessera->socio, $tessera->associazione)
            ? FormatoStampaTessera::CR80 : FormatoStampaTessera::A4;
    }

    /**
     * Disegno in uso: quello del tipo di socio, altrimenti quello generico.
     * Si leggono una volta sola per associazione, non a ogni tessera.
     *
     * @return array{disegno: Disegno, sfondi: array<string, string>}|null
     */
    private function disegnoPer(Socio $socio, Associazione $associazione): ?array
    {
        if (! isset($this->disegni[$associazione])) {
            $disegni = [];
            $modelli = TesseraTemplate::allTenants()->with('media')
                ->where('associazione_id', $associazione->id)
                ->where('attivo', true)
                ->whereNotNull('disegno')
                ->orderBy('created_at')->orderBy('id')
                ->get();
            foreach ($modelli as $modello) {
                $disegno = DisegnoTessera::leggi($modello->disegno);
                if ($disegno !== null) {
                    $disegni[(string) $modello->tipo_socio_id] ??= ['disegno' => $disegno, 'sfondi' => $this->sfondo->file($modello)];
                }
            }
            $this->disegni[$associazione] = $disegni;
        }

        $disegni = $this->disegni[$associazione];

        return $disegni[(string) $socio->tipo_socio_id] ?? $disegni[''] ?? null;
    }

    /** File del logo, null se non c'è o sta su un altro sito. */
    public function logoPercorso(Associazione $associazione): ?string
    {
        if (! isset($this->loghi[$associazione])) {
            $logo = app(LogoAssociazione::class);
            $this->loghi[$associazione] = [$logo->percorso($associazione) ?? $logo->fileDaUrlLocale((string) $associazione->logo_url)];
        }

        return $this->loghi[$associazione][0];
    }

    /**
     * Valori dei dati ammessi nel disegno (DisegnoTessera::CAMPI).
     *
     * @return array<string, string>
     */
    private function valori(Tessera $tessera, Socio $socio, Associazione $associazione): array
    {
        return [
            'nome_completo' => $socio->nome_completo,
            'nome' => (string) $socio->nome,
            'cognome' => (string) $socio->cognome,
            'numero_socio' => (string) $socio->numero_socio,
            'numero_socio_breve' => DisegnoTessera::numeroBreve((string) $socio->numero_socio),
            'numero_tessera' => (string) $tessera->numero_tessera,
            'anno' => AnnoSociale::per($associazione)->etichetta((int) $tessera->anno_validita),
            'data_scadenza' => $tessera->data_scadenza->format('d/m/Y'),
            'data_emissione' => $tessera->data_emissione->format('d/m/Y'),
            'tipo_socio' => (string) $socio->tipoSocio?->nome,
            'categoria' => (string) $socio->categoriaSocio?->nome,
            'associazione' => (string) $associazione->nome,
        ];
    }

    /**
     * Dati di una tessera per i layout di stampa (A4 storico, CR80, A4 da 10):
     * socio, QR, costo, testo del template completo e ridotto, foto e scadenza.
     *
     * Le immagini delle card (foto in base64 e QR in PNG) servono solo ai
     * layout CR80 e A4 da 10: con $conImmaginiCard=false restano stringhe
     * vuote, così l'A4 storico, anche in stampa massiva, non tiene in memoria
     * una foto per tessera.
     *
     * Se il socio è già precaricato sulla tessera (stampa massiva a blocchi,
     * #58) si usa quello, senza una query per tessera.
     *
     * @return Card
     */
    public function datiCard(Tessera $tessera, Associazione $associazione, bool $conImmaginiCard = true, FormatoStampaTessera $formato = FormatoStampaTessera::CR80): array
    {
        if ($tessera->relationLoaded('socio') && $tessera->socio !== null) {
            /** @var Socio $socio */
            $socio = $tessera->socio;
            $socio->loadMissing(['tipoSocio', 'categoriaSocio']);
        } else {
            /** @var Socio $socio */
            $socio = $tessera->socio()->withoutGlobalScopes()->with(['tipoSocio', 'categoriaSocio'])->firstOrFail();
        }

        $qrUrl = $this->qr->urlPerStampa($tessera);
        $qrUri = $this->qr->perPdf($qrUrl);

        $costo = $socio->tipoSocio->costo_tessera ?? $associazione->costo_tessera;
        $testo = $this->testoTessera($tessera, $socio, $associazione, $qrUri, $qrUrl);

        $disegno = $conImmaginiCard ? $this->disegnoPer($socio, $associazione) : null;

        return [
            'tessera' => $tessera,
            'socio' => $socio,
            'qrUri' => $qrUri,
            'costoStr' => $costo !== null ? '€ '.number_format((float) $costo, 2, ',', '.') : '',
            'testoTessera' => $testo,
            'testoRidotto' => $this->testoRidotto($testo),
            'fotoUri' => $conImmaginiCard && $disegno === null ? $this->fotoDataUri($socio) : '',
            'validoFinoAl' => $tessera->data_scadenza->format('d/m/Y'),
            'disegno' => $disegno === null ? null : $this->impagina->impagina($disegno['disegno'], $disegno['sfondi'], [
                'valori' => $this->valori($tessera, $socio, $associazione),
                'qr' => $qrUri,
                'logo' => $this->logoPercorso($associazione),
                'foto' => $socio->fotoPercorso(),
            ], ...$formato->misureCard()),
        ];
    }

    /**
     * Versione ridotta del testo del template per le card piccole: testo
     * semplice su una riga, senza markup (né l'immagine del {QR_CODE}),
     * troncato. Va escapato in vista.
     */
    public function testoRidotto(string $testoHtml, int $limite = 140): string
    {
        if ($testoHtml === '') {
            return '';
        }

        $testo = strip_tags(html_entity_decode(strip_tags(str_ireplace(['<br />', '<br>'], ' ', $testoHtml)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $testo = trim((string) preg_replace('/\s+/u', ' ', $testo));

        return Str::limit($testo, $limite);
    }

    /**
     * Testo del corpo tessera con placeholder risolti (spec §6.4).
     * Precedenza: template per tipo socio → template generico (entrambi attivi,
     * fix del legacy che ignorava il flag) → testo_tessera della categoria.
     * Restituisce HTML già escapato (newline → <br>); {QR_CODE} diventa l'immagine.
     */
    public function testoTessera(Tessera $tessera, Socio $socio, Associazione $associazione, string $qrUri, string $qrUrl): string
    {
        $template = TesseraTemplate::allTenants()
            ->where('associazione_id', $associazione->id)
            ->where('attivo', true)
            // Un modello creato solo per il disegno non ha testo
            ->where('contenuto', '<>', '')
            ->where(function ($q) use ($socio) {
                $q->whereNull('tipo_socio_id');
                if ($socio->tipo_socio_id) {
                    $q->orWhere('tipo_socio_id', $socio->tipo_socio_id);
                }
            })
            ->orderByRaw('(tipo_socio_id is null) asc')
            ->first();

        $contenuto = $template?->contenuto ?: $socio->categoriaSocio?->testo_tessera;

        if (empty($contenuto)) {
            return '';
        }

        $valori = array_map(fn (string $valore): string => e($valore), $this->placeholders($tessera, $socio, $associazione, $qrUrl));
        $valori['{QR_CODE}'] = $qrUri === '' ? '' : '<img src="'.e($qrUri).'" style="width: 90px; height: 90px;" alt="">';

        return nl2br(strtr(e($contenuto), $valori));
    }

    /**
     * @return array<string, string>
     */
    private function placeholders(Tessera $tessera, Socio $socio, Associazione $associazione, string $qrUrl): array
    {
        return [
            '{ASSOCIAZIONE_NOME}' => (string) $associazione->nome,
            '{ASSOCIAZIONE_CODICE_FISCALE}' => (string) $associazione->codice_fiscale,
            '{ASSOCIAZIONE_PARTITA_IVA}' => (string) $associazione->partita_iva,
            '{ASSOCIAZIONE_INDIRIZZO}' => (string) $associazione->indirizzo,
            '{ASSOCIAZIONE_CITTA}' => (string) $associazione->citta,
            '{ASSOCIAZIONE_PROVINCIA}' => (string) $associazione->provincia,
            '{ASSOCIAZIONE_CAP}' => (string) $associazione->cap,
            '{ASSOCIAZIONE_EMAIL}' => (string) $associazione->email,
            '{ASSOCIAZIONE_TELEFONO}' => (string) $associazione->telefono,
            '{NOME}' => (string) $socio->nome,
            '{COGNOME}' => (string) $socio->cognome,
            '{NOME_COMPLETO}' => $socio->nome_completo,
            '{NUMERO_SOCIO}' => (string) $socio->numero_socio,
            '{CODICE_FISCALE}' => (string) $socio->codice_fiscale,
            '{INDIRIZZO}' => (string) $socio->indirizzo,
            '{CITTA}' => (string) $socio->citta,
            '{PROVINCIA}' => (string) $socio->provincia,
            '{CAP}' => (string) $socio->cap,
            '{TIPO_SOCIO}' => (string) ($socio->tipoSocio?->nome),
            '{CATEGORIA_SOCIO}' => (string) ($socio->categoriaSocio?->nome),
            '{NUMERO_TESSERA}' => (string) $tessera->numero_tessera,
            // "2026", o "2026/27" con il tesseramento a stagione (issue #83)
            '{ANNO_VALIDITA}' => AnnoSociale::per($associazione)->etichetta((int) $tessera->anno_validita),
            '{DATA_EMISSIONE}' => OraItaliana::oggi()->format('d/m/Y'),
            '{DATA_SCADENZA}' => $tessera->data_scadenza->format('d/m/Y'),
            '{QR_URL}' => $qrUrl,
        ];
    }

    /** Foto del socio in data URI per dompdf, stringa vuota se assente. */
    private function fotoImg(Socio $socio): string
    {
        $uri = $this->fotoDataUri($socio);
        if ($uri === '') {
            return '';
        }

        return '<img src="'.e($uri).'" style="width:80px; height:100px; border:1px solid #ccc;" alt="">';
    }

    /** Data URI della foto del socio, stringa vuota se assente. */
    public function fotoDataUri(Socio $socio): string
    {
        $percorso = $socio->fotoPercorso();
        if ($percorso === null) {
            return '';
        }

        $mime = mime_content_type($percorso) ?: 'image/jpeg';

        return 'data:'.$mime.';base64,'.base64_encode((string) file_get_contents($percorso));
    }

    /** Tag <img> del logo per dompdf (LogoAssociazione). */
    private function logoImg(Associazione $associazione, FormatoStampaTessera $formato = FormatoStampaTessera::A4): string
    {
        return app(LogoAssociazione::class)->imgPdf($associazione, $formato->stileLogo());
    }
}
