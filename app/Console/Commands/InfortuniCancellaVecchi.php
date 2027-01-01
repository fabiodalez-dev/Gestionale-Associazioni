<?php

namespace App\Console\Commands;

use App\Models\Sinistro;
use App\Support\OraItaliana;
use Illuminate\Console\Command;

class InfortuniCancellaVecchi extends Command
{
    protected $signature = 'infortuni:cancella-vecchi';

    protected $description = 'Cancella le schede degli infortuni chiusi da più di dieci anni, con i loro file';

    public function handle(): int
    {
        $vecchi = Sinistro::query()->withoutGlobalScopes()->whereDate('chiuso_il', '<', OraItaliana::giorno()->subYears(Sinistro::ANNI_CONSERVAZIONE))->get();
        // Uno per volta: con il modello vanno via anche i file
        $vecchi->each->delete();
        $this->info('Schede cancellate: '.$vecchi->count());

        return self::SUCCESS;
    }
}
