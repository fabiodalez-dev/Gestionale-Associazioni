<?php

namespace App\Services\Prenotazioni;

use App\Models\Associazione;
use App\Models\Evento;
use App\Models\Prenotazione;
use App\Models\Socio;
use App\Services\Struttura\LogoAssociazione;
use App\Services\Tessere\TesseraQrService;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as PdfBuilder;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;

/**
 * Biglietto della prenotazione: URL firmato di verifica, QR (SVG/data URI)
 * e PDF (dompdf) con brand dell'associazione, dati evento, nominativo,
 * posti, codice PRN e QR grande.
 *
 * Il QR contiene l'URL firmato di /verifica-biglietto/{qr_token}: la firma
 * (APP_KEY) rende il biglietto tamper-evident, il token (64 hex, unique
 * globale) è il capability token della prenotazione.
 */
class BigliettoService
{
    public function __construct(private readonly TesseraQrService $qr) {}

    /**
     * URL pubblico firmato di verifica del biglietto (basato su APP_URL).
     */
    public function signedUrl(Prenotazione $prenotazione): string
    {
        return URL::signedRoute('biglietti.verifica', ['token' => $prenotazione->qr_token]);
    }

    /**
     * SVG raw del QR del biglietto per le pagine (nei PDF serve perPdf).
     */
    public function qrSvg(Prenotazione $prenotazione, int $scale = 3): string
    {
        return $this->qr->generateSvg($this->signedUrl($prenotazione), $scale);
    }

    /**
     * PNG come data URI base64, per i tag <img> (QR inline area riservata).
     */
    public function qrDataUri(Prenotazione $prenotazione, int $scale = 3): string
    {
        return $this->qr->generateDataUri($this->signedUrl($prenotazione), $scale);
    }

    /**
     * Risposta HTTP con il PDF del biglietto inline (biglietto_{codice}.pdf).
     */
    public function pdfResponse(Prenotazione $prenotazione): Response
    {
        return $this->pdf($prenotazione)->stream($this->pdfFilename($prenotazione));
    }

    /**
     * Contenuto binario del PDF (per gli allegati email delle notifiche).
     */
    public function pdfBinary(Prenotazione $prenotazione): string
    {
        return $this->pdf($prenotazione)->output();
    }

    public function pdfFilename(Prenotazione $prenotazione): string
    {
        return 'biglietto_'.str_replace('-', '_', $prenotazione->codice).'.pdf';
    }

    /**
     * Builder dompdf del biglietto. Le relazioni sono caricate senza global
     * scope tenant: il PDF può essere generato anche fuori dal contesto del
     * tenant (es. reinvio da admin, job di notifica in coda).
     */
    private function pdf(Prenotazione $prenotazione): PdfBuilder
    {
        /** @var Evento $evento */
        $evento = $prenotazione->evento()->withoutGlobalScope('associazione')->firstOrFail();
        $account = $prenotazione->account_id === null ? null : $prenotazione->account()->withoutGlobalScope('associazione')->firstOrFail();
        /** @var Associazione $associazione */
        $associazione = $prenotazione->associazione()->firstOrFail();
        $socioTutelato = $prenotazione->socio_tutelato_id !== null
            ? Socio::forAssociazione($prenotazione->associazione_id)->withTrashed()->find($prenotazione->socio_tutelato_id)
            : null;

        return Pdf::loadView('pubblico.biglietti.pdf', [
            'prenotazione' => $prenotazione,
            'evento' => $evento,
            'intestatario' => $socioTutelato !== null ? $socioTutelato->nome_completo
                : ($prenotazione->socio_tutelato_id === null && $account !== null ? $account->nome_completo : 'Socio archiviato'),
            'associazione' => $associazione,
            'qr' => $this->qr->perPdf($this->signedUrl($prenotazione), 6),
            'logoImg' => $this->logoImg($associazione),
        ])
            ->setPaper('a4', 'portrait')
            ->setOption('isRemoteEnabled', false)
            ->setOption('defaultFont', 'DejaVu Sans');
    }

    /** Tag <img> del logo per dompdf (LogoAssociazione). */
    private function logoImg(Associazione $associazione): string
    {
        return app(LogoAssociazione::class)->imgPdf($associazione);
    }
}
