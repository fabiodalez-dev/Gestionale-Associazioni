<?php

namespace App\Console\Commands;

use App\Models\ModuloOnline;
use Illuminate\Console\Command;

/** Risposte ai moduli online oltre i giorni di conservazione scelti per il modulo. */
class ModuliCancellaRisposte extends Command
{
    protected $signature = 'moduli:cancella-risposte';

    protected $description = 'Cancella le risposte ai moduli online oltre il tempo di conservazione, con i loro file';

    public function handle(): int
    {
        $cancellate = 0;
        foreach (ModuloOnline::query()->withoutGlobalScopes()->cursor() as $modulo) {
            $modulo->risposteScadute()->lazyById(200)->each(function ($risposta) use (&$cancellate): void {
                $risposta->delete();
                $cancellate++;
            });
        }
        $this->info('Risposte cancellate: '.$cancellate);

        return self::SUCCESS;
    }
}
