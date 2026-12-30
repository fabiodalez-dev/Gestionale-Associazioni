<?php

namespace App\Services\Economia;

use App\Models\Associazione;
use App\Models\Esercizio;
use App\Models\FatturaEmessa;
use App\Models\RaccoltaFondi;
use App\Services\Struttura\LogoAssociazione;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as Documento;

/** Rendiconti e fatture in PDF: gli stessi dalle pagine e nei fascicoli. */
class PdfContabili
{
    public function __construct(private readonly LogoAssociazione $logo) {}

    /** @param  'D'|'E'  $modello */
    public function rendiconto(Associazione $associazione, int $anno, string $modello): Documento
    {
        $calendario = CalendarioEsercizi::per($associazione);

        return $this->crea('economia.rendiconto.pdf', $associazione, [
            'rendiconto' => new RendicontoPerCassa($anno, $calendario),
            'chiusura' => Esercizio::chiusoIl($associazione->id, $calendario->al($anno)),
            'modello' => $modello,
        ]);
    }

    public function raccolta(Associazione $associazione, RaccoltaFondi $raccolta): Documento
    {
        return $this->crea('economia.raccolte.pdf', $associazione, [
            'raccolta' => $raccolta,
            'movimenti' => $raccolta->movimenti()->orderBy('data')->get(),
        ]);
    }

    /** @param  bool  $recapiti  anche indirizzo e codice fiscale del cliente */
    public function fattura(Associazione $associazione, FatturaEmessa $fattura, bool $recapiti): Documento
    {
        return $this->crea('fatture.pdf', $associazione, [
            'fattura' => $fattura,
            'cliente' => $fattura->cliente ?? $fattura->contattoEsterno?->toArray() ?? [],
            'recapiti' => $recapiti,
        ]);
    }

    /** @param  array<string, mixed>  $dati */
    private function crea(string $vista, Associazione $associazione, array $dati): Documento
    {
        return Pdf::loadView($vista, $dati + [
            'associazione' => $associazione,
            'logoImg' => $this->logo->imgPdf($associazione, 'height:60px; width:auto;'),
        ])->setOption('isRemoteEnabled', false);
    }
}
