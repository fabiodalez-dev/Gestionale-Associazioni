<?php

namespace App\Jobs;

use App\Models\Associazione;
use App\Services\Rinnovi\StampaMassivaInCoda;
use App\Services\Rinnovi\StampaMassivaTessereService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Un blocco della stampa massiva tessere in coda (#58): un PDF
 * parte-NNN.pdf nella cartella del lotto. Un blocco già scritto (job
 * ripetuto) viene riscritto uguale.
 */
class RenderBloccoTessere implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    /** Secondi: un blocco di tessere con dompdf, con margine. */
    public int $timeout = 300;

    /**
     * @param  list<string>  $ids
     */
    public function __construct(
        public string $associazioneId,
        public array $ids,
        public string $lotto,
        public int $parte,
    ) {}

    public function handle(StampaMassivaTessereService $stampa, StampaMassivaInCoda $coda): void
    {
        $cartella = $coda->cartella($this->lotto);
        $associazione = Associazione::query()->find($this->associazioneId);

        // Lotto già ripulito o associazione eliminata: niente da stampare
        if ($cartella === null || $associazione === null) {
            return;
        }

        $stampa->renderizzaBlocco($associazione, $this->ids, sprintf('%s/parte-%03d.pdf', $cartella, $this->parte));
    }
}
