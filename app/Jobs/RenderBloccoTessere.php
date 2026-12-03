<?php

namespace App\Jobs;

use App\Models\Associazione;
use App\Services\Rinnovi\StampaMassivaInCoda;
use App\Services\Rinnovi\StampaMassivaTessereService;
use App\Services\Tessere\FormatoStampaTessera;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;

/**
 * Un blocco della stampa massiva tessere in coda (#58): un PDF
 * parte-NNN.pdf nella cartella del lotto. Un blocco già scritto (job
 * ripetuto) viene riscritto uguale. Il formato (issue #47) è quello
 * scelto alla richiesta: si serializza come valore dell'enum.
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
        public string $formato = FormatoStampaTessera::A4->value,
    ) {}

    public function handle(StampaMassivaTessereService $stampa, StampaMassivaInCoda $coda): void
    {
        $cartella = $coda->cartella($this->lotto);
        $associazione = Associazione::query()->find($this->associazioneId);

        // Lotto già ripulito (la coda è rimasta indietro oltre la pulizia dei
        // temporanei) o associazione eliminata: la stampa non può finire. Il
        // job fallisce subito, senza altri tentativi, così la catena si ferma
        // e il suo catch avvisa chi l'ha chiesta
        if ($cartella === null || $associazione === null) {
            $this->fail(new RuntimeException("Stampa massiva tessere: lotto {$this->lotto} non più disponibile."));

            return;
        }

        $stampa->renderizzaBlocco(
            $associazione,
            $this->ids,
            sprintf('%s/parte-%03d.pdf', $cartella, $this->parte),
            FormatoStampaTessera::daValore($this->formato),
        );
    }
}
