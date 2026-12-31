<?php

namespace App\Services\Pdf;

use Barryvdh\DomPDF\PDF;
use Dompdf\Adapter\CPDF;

/**
 * PDF/A-3b, il formato da archivio chiesto dal RUNTS: caratteri e profilo dei
 * colori sono dentro il file. Lo scrive dompdf, senza un validatore dietro: non
 * va promesso che ogni portale lo accetti. dompdf crea il foglio prima di leggere le
 * opzioni, quindi va acceso anche lì.
 */
final class PdfArchivio
{
    /** @param  PDF  $pdf  la vista deve scegliere DejaVu Sans per tutto: un carattere non incorporabile ferma dompdf */
    public static function output(PDF $pdf): string
    {
        $pdf->setOption('isPdfAEnabled', true);
        $foglio = $pdf->getDomPDF()->getCanvas();
        if ($foglio instanceof CPDF) {
            $foglio->get_cpdf()->enablePdfACompliance();
        }

        return $pdf->output();
    }
}
