<?php

namespace App\Jobs;

use App\Models\Utente;
use App\Notifications\Rinnovi\StampaMassivaTesserePronta;
use App\Services\Pdf\PdfABlocchi;
use App\Services\Rinnovi\StampaMassivaInCoda;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Ultimo job della stampa massiva in coda (#58): ZIP delle parti e
 * notifica a chi ha chiesto la stampa, con il link firmato al download.
 */
class CompletaStampaMassivaTessere implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public string $lotto,
        public int $parti,
    ) {}

    public function handle(StampaMassivaInCoda $coda, PdfABlocchi $pdf): void
    {
        $cartella = $coda->cartella($this->lotto);
        $manifesto = $coda->manifesto($this->lotto);

        if ($cartella === null || $manifesto === null) {
            return;
        }

        $parti = [];
        for ($parte = 1; $parte <= $this->parti; $parte++) {
            $percorso = sprintf('%s/parte-%03d.pdf', $cartella, $parte);
            if (is_file($percorso)) {
                $parti[] = $percorso;
            }
        }

        $pdf->comprimi($parti, $cartella.'/'.basename($manifesto['file']));

        Utente::query()->find($manifesto['utente_id'])
            ?->notify(new StampaMassivaTesserePronta($this->lotto, $coda->urlDownload($this->lotto), $manifesto['tessere']));
    }
}
