<?php

namespace App\Support;

use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Per i passaggi best-effort che possono girare dentro una transazione altrui.
 * Un deadlock o un lock scaduto lì dentro ha già annullato o compromesso la
 * transazione: ingoiarlo farebbe salvare il resto fuori transazione. Si
 * rilancia, così chi l'ha aperta riprova da capo o fallisce in modo esplicito.
 */
trait RilanciaConflitti
{
    use DetectsConcurrencyErrors;

    protected function rilanciaConflitto(Throwable $e): void
    {
        if (DB::transactionLevel() > 0 && $this->causedByConcurrencyError($e)) {
            throw $e;
        }
    }
}
