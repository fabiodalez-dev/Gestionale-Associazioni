<?php

namespace App\Console\Commands;

use App\Services\Installer\AllineamentoSchemaService;
use Illuminate\Console\Command;

/**
 * Aggiunge tabelle e colonne che mancano rispetto a
 * database/installer/schema.sql (mai DROP, mai modifiche di tipo).
 * Eseguito dall'aggiornamento in-app subito dopo migrate; scrive l'esito in
 * storage/app/schema-allineato.json.
 */
class AllineaSchema extends Command
{
    protected $signature = 'app:allinea-schema';

    protected $description = 'Aggiunge allo schema del database le tabelle e le colonne mancanti rispetto a schema.sql';

    public function handle(AllineamentoSchemaService $servizio): int
    {
        $esito = $servizio->allinea();

        // Migration in sospeso: nessun marcatore, così il primo caricamento
        // dopo il migrate allinea ancora
        if ($esito['motivo'] === AllineamentoSchemaService::MOTIVO_MIGRATION) {
            AllineamentoSchemaService::registra($esito, 'app:allinea-schema');
            $this->error($esito['motivo']);

            return self::FAILURE;
        }

        // Lock occupato: un altro processo sta allineando e il marcatore lo
        // scrive lui
        if (! $esito['lock_occupato']) {
            $servizio->scriviMarcatore($esito);
        }
        AllineamentoSchemaService::registra($esito, 'app:allinea-schema');

        if (! $esito['eseguito']) {
            $this->warn((string) $esito['motivo']);

            return self::SUCCESS;
        }

        foreach ($esito['tabelle_aggiunte'] as $tabella) {
            $this->line("Tabella creata: {$tabella}");
        }
        foreach ($esito['colonne_aggiunte'] as $colonna) {
            $this->line("Colonna aggiunta: {$colonna}");
        }
        foreach ($esito['errori'] as $errore) {
            $this->error($errore);
        }

        $this->info(sprintf(
            'Schema allineato: %d tabelle e %d colonne aggiunte, %d errori.',
            count($esito['tabelle_aggiunte']),
            count($esito['colonne_aggiunte']),
            count($esito['errori']),
        ));

        return $esito['errori'] === [] ? self::SUCCESS : self::FAILURE;
    }
}
