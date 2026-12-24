<?php

namespace App\Jobs;

use App\Services\Esportazione\ImportaAssociazione;
use App\Services\Rinnovi\StampaMassivaInCoda;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Un giro di importazione di un'associazione: se non basta si rimette in coda. */
class ProseguiImportazione implements ShouldQueue
{
    use Queueable;

    /** I dati entrano in una volta sola o per niente: un secondo tentativo da solo non aiuta. */
    public int $tries = 1;

    public int $timeout = 300;

    public function handle(ImportaAssociazione $servizio): void
    {
        if (! $servizio->prosegui()) {
            self::dispatch()->onQueue(StampaMassivaInCoda::CODA);
        }
    }

    public function failed(?Throwable $e): void
    {
        app(ImportaAssociazione::class)->fallita($e?->getMessage() ?? 'Tempo scaduto.');
    }
}
