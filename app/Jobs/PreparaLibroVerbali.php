<?php

namespace App\Jobs;

use App\Models\Utente;
use App\Notifications\Verbali\LibroVerbaliPronto;
use App\Services\Verbali\LibroVerbali;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Scrive il PDF del libro dei verbali e avvisa chi l'ha chiesto. */
class PreparaLibroVerbali implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    /** Secondi: sotto il retry_after della coda. */
    public int $timeout = 300;

    public function __construct(public string $lotto, public string $utenteId) {}

    public function handle(LibroVerbali $libro): void
    {
        $this->avvisa($libro->prepara($this->lotto));
    }

    public function failed(?Throwable $e): void
    {
        $this->avvisa(null);
    }

    private function avvisa(?string $url): void
    {
        Utente::query()->withoutGlobalScopes()->find($this->utenteId)?->notify(new LibroVerbaliPronto($url));
    }
}
