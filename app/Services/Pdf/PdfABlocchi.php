<?php

namespace App\Services\Pdf;

use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use ZipArchive;

/**
 * PDF massivi a blocchi (#58): invece di un unico Pdf::loadView con tutte
 * le righe in memoria, ogni blocco di righe diventa un PDF a sé, scritto
 * su disco in storage/app/tmp e liberato prima del blocco successivo.
 *
 * - un solo blocco: si risponde con quel PDF;
 * - più blocchi: ZIP con parte-001.pdf, parte-002.pdf… (nessuna fusione:
 *   FPDI non è tra le dipendenze).
 *
 * I blocchi arrivano da un iterabile (tipicamente una LazyCollection a
 * chunk): chi chiama prepara i dati di un blocco alla volta, con le
 * relazioni precaricate per blocco.
 */
class PdfABlocchi
{
    /** Cartella dei file temporanei, sotto storage/app. */
    public const CARTELLA_TMP = 'tmp/pdf-blocchi';

    /** Ore dopo le quali la pulizia schedulata cancella i temporanei. */
    public const ORE_CONSERVAZIONE_TMP = 24;

    /**
     * @param  iterable<int, array<string, mixed>>  $blocchi  dati della vista per ogni blocco
     * @param  array<string, mixed>  $opzioni  carta (paper, orientation) e opzioni dompdf
     */
    public function rispondi(iterable $blocchi, string $vista, string $nomeBase, array $opzioni = [], bool $inline = false): Response
    {
        $cartella = $this->nuovaCartella();
        $parti = $this->renderizza($blocchi, $vista, $cartella, $opzioni);

        if ($parti === []) {
            File::deleteDirectory($cartella);

            return response('Nessun contenuto da stampare.', 404);
        }

        if (count($parti) === 1) {
            $risposta = new BinaryFileResponse($parti[0], 200, ['Content-Type' => 'application/pdf']);
            $risposta->setContentDisposition($inline ? 'inline' : 'attachment', $nomeBase.'.pdf');

            return $risposta->deleteFileAfterSend();
        }

        $zip = $this->comprimi($parti, $cartella.'/'.$nomeBase.'.zip');

        $risposta = new BinaryFileResponse($zip, 200, ['Content-Type' => 'application/zip']);
        $risposta->setContentDisposition('attachment', $nomeBase.'.zip');

        return $risposta->deleteFileAfterSend();
    }

    /**
     * Un PDF per blocco nella cartella indicata; ritorna i percorsi in ordine.
     *
     * @param  iterable<int, array<string, mixed>>  $blocchi
     * @param  array<string, mixed>  $opzioni
     * @return list<string>
     */
    public function renderizza(iterable $blocchi, string $vista, string $cartella, array $opzioni = []): array
    {
        $parti = [];

        foreach ($blocchi as $dati) {
            $percorso = sprintf('%s/parte-%03d.pdf', $cartella, count($parti) + 1);
            $this->renderizzaBlocco($vista, $dati, $percorso, $opzioni);
            $parti[] = $percorso;

            unset($dati);
            gc_collect_cycles();
        }

        return $parti;
    }

    /**
     * @param  array<string, mixed>  $dati
     * @param  array<string, mixed>  $opzioni
     */
    public function renderizzaBlocco(string $vista, array $dati, string $percorso, array $opzioni = []): void
    {
        $pdf = Pdf::loadView($vista, $dati)
            ->setPaper($opzioni['paper'] ?? 'a4', $opzioni['orientation'] ?? 'portrait')
            ->setOption('isRemoteEnabled', false)
            ->setOption('defaultFont', 'DejaVu Sans');

        File::put($percorso, $pdf->output());
        unset($pdf);
    }

    /**
     * @param  list<string>  $parti
     */
    public function comprimi(array $parti, string $destinazione): string
    {
        $zip = new ZipArchive;

        if ($zip->open($destinazione, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Impossibile creare lo ZIP dei PDF.');
        }

        foreach ($parti as $parte) {
            $zip->addFile($parte, basename($parte));
        }

        $zip->close();

        foreach ($parti as $parte) {
            File::delete($parte);
        }

        return $destinazione;
    }

    public function nuovaCartella(): string
    {
        $cartella = storage_path('app/'.self::CARTELLA_TMP.'/'.Str::uuid());
        File::ensureDirectoryExists($cartella);

        return $cartella;
    }

    /**
     * Cancella le cartelle temporanee più vecchie di ORE_CONSERVAZIONE_TMP
     * (risposte interrotte prima dell'invio). Ritorna quante ne ha tolte.
     */
    public function pulisciTemporanei(): int
    {
        $radice = storage_path('app/'.self::CARTELLA_TMP);

        if (! File::isDirectory($radice)) {
            return 0;
        }

        $limite = now()->subHours(self::ORE_CONSERVAZIONE_TMP)->getTimestamp();
        $tolte = 0;

        foreach (File::directories($radice) as $cartella) {
            if (File::lastModified($cartella) < $limite) {
                File::deleteDirectory($cartella);
                $tolte++;
            }
        }

        return $tolte;
    }
}
