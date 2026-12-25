<?php

namespace App\Jobs;

use App\Models\Esportazione;
use App\Services\Economia\FascicoloEsercizio;
use App\Services\Esportazione\EsportaAssociazione;
use App\Services\Rinnovi\StampaMassivaInCoda;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Un giro di preparazione dell'archivio: se non basta si rimette in coda. */
class PreparaEsportazione implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    /** Secondi: un giro ne usa circa 40, più la tabella o lo ZIP già iniziati. */
    public int $timeout = 300;

    public function __construct(public string $esportazioneId) {}

    public function handle(EsportaAssociazione $completa, FascicoloEsercizio $fascicolo): void
    {
        $esportazione = $this->esportazione();
        if ($esportazione !== null && ! ($esportazione->tipo === Esportazione::FASCICOLO ? $fascicolo : $completa)->prosegui($esportazione)) {
            self::dispatch($this->esportazioneId)->onQueue(StampaMassivaInCoda::CODA);
        }
    }

    public function failed(?Throwable $e): void
    {
        $esportazione = $this->esportazione();
        if ($esportazione !== null) {
            app(EsportaAssociazione::class)->fallita($esportazione);
        }
    }

    private function esportazione(): ?Esportazione
    {
        return Esportazione::query()->withoutGlobalScopes()->inPreparazione()->find($this->esportazioneId);
    }
}
