<?php

namespace App\Services\Tessere;

use App\Models\Associazione;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\TesseraTemplate;
use App\Services\Struttura\LogoAssociazione;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Generazione del PDF tessera (riusa il layout A4 del legacy
 * pages/genera-tessera-pdf.php: header con logo, tabella dati + QR,
 * box testo template, firme, nota di validità).
 */
class TesseraPdfRenderer
{
    public function __construct(private readonly TesseraQrService $qr) {}

    /**
     * Risposta HTTP con il PDF inline (filename tessera_{numero_socio}.pdf).
     * Il formato sceglie vista e carta (issue #47); senza formato resta l'A4 storico.
     */
    public function render(Tessera $tessera, FormatoStampaTessera $formato = FormatoStampaTessera::A4): Response
    {
        /** @var Associazione $associazione */
        $associazione = $tessera->associazione()->firstOrFail();

        $card = $this->datiCard($tessera, $associazione, $formato !== FormatoStampaTessera::A4);
        $socio = $card['socio'];

        $dati = $formato === FormatoStampaTessera::A4
            ? [
                'tessera' => $tessera,
                'socio' => $socio,
                'associazione' => $associazione,
                'qrSvg' => $card['qrSvg'],
                'costoStr' => $card['costoStr'],
                'testoTessera' => $card['testoTessera'],
                'logoImg' => $this->logoImg($associazione),
                'fotoImg' => $this->fotoImg($socio),
                'dataOggi' => now()->format('d/m/Y'),
                'validoFinoAl' => $card['validoFinoAl'],
            ]
            : [
                'associazione' => $associazione,
                'pagine' => collect([$card]),
                'layout' => $formato->layout(),
                'logoImg' => $this->logoImg($associazione, $formato),
                'dataOggi' => now()->format('d/m/Y'),
            ];

        $pdf = Pdf::loadView($formato->vistaSingola(), $dati)
            ->setPaper($formato->carta(), $formato->orientamento())
            ->setOption('isRemoteEnabled', false)
            ->setOption('defaultFont', 'DejaVu Sans');

        return $pdf->stream('tessera_'.($socio->numero_socio ?: 'socio').'.pdf');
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
     * @return array{tessera: Tessera, socio: Socio, qrSvg: string, qrUri: string, costoStr: string, testoTessera: string, testoRidotto: string, fotoUri: string, validoFinoAl: string}
     */
    public function datiCard(Tessera $tessera, Associazione $associazione, bool $conImmaginiCard = true): array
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
        $qrSvg = $this->qr->generateSvg($qrUrl, 3);

        $costo = $socio->tipoSocio->costo_tessera ?? $associazione->costo_tessera;
        $testo = $this->testoTessera($tessera, $socio, $associazione, $qrSvg, $qrUrl);

        return [
            'tessera' => $tessera,
            'socio' => $socio,
            'qrSvg' => $qrSvg,
            // dompdf non disegna l'<svg> inline: sulle card il QR va come immagine PNG
            'qrUri' => $conImmaginiCard ? $this->qr->generateDataUri($qrUrl, 4) : '',
            'costoStr' => $costo !== null ? '€ '.number_format((float) $costo, 2, ',', '.') : '',
            'testoTessera' => $testo,
            'testoRidotto' => $this->testoRidotto($testo),
            'fotoUri' => $conImmaginiCard ? $this->fotoDataUri($socio) : '',
            'validoFinoAl' => $tessera->data_scadenza->format('d/m/Y'),
        ];
    }

    /**
     * Versione ridotta del testo del template per le card piccole: testo
     * semplice su una riga, senza markup (né l'eventuale SVG del {QR_CODE}),
     * troncato. Va escapato in vista.
     */
    public function testoRidotto(string $testoHtml, int $limite = 140): string
    {
        if ($testoHtml === '') {
            return '';
        }

        $testo = html_entity_decode(strip_tags(str_ireplace(['<br />', '<br>'], ' ', $testoHtml)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // Lo SVG del {QR_CODE} arriva escapato: dopo il decode va tolto come markup
        $testo = strip_tags((string) preg_replace('/<svg\b.*?<\/svg>/is', ' ', $testo));
        $testo = trim((string) preg_replace('/\s+/u', ' ', $testo));

        return Str::limit($testo, $limite);
    }

    /**
     * Testo del corpo tessera con placeholder risolti (spec §6.4).
     * Precedenza: template per tipo socio → template generico (entrambi attivi,
     * fix del legacy che ignorava il flag) → testo_tessera della categoria.
     * Restituisce HTML già escapato (newline → <br>).
     */
    public function testoTessera(Tessera $tessera, Socio $socio, Associazione $associazione, string $qrSvg, string $qrUrl): string
    {
        $template = TesseraTemplate::allTenants()
            ->where('associazione_id', $associazione->id)
            ->where('attivo', true)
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

        $rendered = strtr($contenuto, $this->placeholders($tessera, $socio, $associazione, $qrSvg, $qrUrl));

        return nl2br(e($rendered));
    }

    /**
     * @return array<string, string>
     */
    private function placeholders(Tessera $tessera, Socio $socio, Associazione $associazione, string $qrSvg, string $qrUrl): array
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
            '{DATA_EMISSIONE}' => now()->format('d/m/Y'),
            '{DATA_SCADENZA}' => $tessera->data_scadenza->format('d/m/Y'),
            '{QR_CODE}' => $qrSvg,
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
