<?php

namespace App\Services\Installer;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Allineamento dello schema dopo un aggiornamento: confronta il database
 * reale (information_schema) con database/installer/schema.sql e aggiunge
 * le tabelle e le colonne mancanti, con la definizione presa dal dump.
 *
 * Serve quando una migration è stata registrata ma non ha prodotto tutto
 * (aggiornamento interrotto, migration modificata dopo il rilascio, tabella
 * cancellata a mano). Fa SOLO aggiunte: mai DROP, mai modifiche di tipo,
 * mai dati toccati. Gli indici e i vincoli (UNIQUE, KEY, FOREIGN KEY) di
 * una colonna aggiunta non vengono creati: finiscono in indici_non_applicati
 * e la pagina di salute li segnala. Gira sotto GET_LOCK('<db>_allinea_schema', 0): se un
 * altro processo sta già allineando, non fa nulla.
 *
 * L'esito dell'ultimo giro sta nel marcatore storage/app/schema-allineato.json
 * ({versione, data, esito}): il middleware AllineaSchemaDopoAggiornamento lo
 * confronta con VERSION al primo caricamento dopo un cambio di versione,
 * SchemaAllineatoCheck lo mostra nella pagina di salute.
 *
 * @phpstan-type Esito array{eseguito: bool, lock_occupato: bool, motivo: ?string, tabelle_aggiunte: list<string>, colonne_aggiunte: list<string>, indici_non_applicati: list<string>, errori: list<string>}
 */
class AllineamentoSchemaService
{
    private const MOTIVO_DRIVER = 'Database non MySQL/MariaDB: l\'allineamento dello schema non si applica.';

    public const MOTIVO_MIGRATION = 'Ci sono migration non ancora eseguite: lancia prima php artisan migrate, l\'allineamento dello schema viene dopo.';

    /**
     * Migration presenti nel progetto (database/migrations e cartelle
     * registrate dai pacchetti) ma non ancora registrate nella tabella
     * migrations. Senza registro (database non installato) la lista è vuota:
     * a quel caso pensa allineaSenzaLock().
     *
     * @return list<string>
     */
    public function migrationInSospeso(): array
    {
        $migrator = app('migrator');
        if (! $migrator->repositoryExists()) {
            return [];
        }

        $file = $migrator->getMigrationFiles(array_merge([database_path('migrations')], $migrator->paths()));

        return array_values(array_diff(array_keys($file), $migrator->getRepository()->getRan()));
    }

    private static function driverSupportato(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }

    /**
     * Allinea lo schema, prendendo il lock.
     *
     * @return Esito
     */
    public function allinea(?string $sql = null): array
    {
        if (! self::driverSupportato()) {
            return self::esito(false, self::MOTIVO_DRIVER);
        }

        if ($this->migrationInSospeso() !== []) {
            return self::esito(false, self::MOTIVO_MIGRATION);
        }

        return $this->conLock(fn (Connection $db): array => $this->allineaSenzaLock($db, $sql)) ?? ['lock_occupato' => true] + self::esito(false, 'Un altro processo sta già allineando lo schema: nessuna modifica.');
    }

    /**
     * Primo caricamento dopo un cambio di versione (middleware): lock con
     * timeout 0, poi rilegge il marcatore (doppio controllo: un'altra
     * richiesta potrebbe averlo appena aggiornato) e solo se è ancora di
     * un'altra versione ripara e lo riscrive.
     *
     * @return Esito|null null se non serviva o se il lock era occupato
     */
    public function allineaSeVersioneCambiata(): ?array
    {
        if (! $this->versioneCambiata()) {
            return null;
        }

        if (! self::driverSupportato()) {
            // Niente da allineare e niente marcatore: resterebbe a dire
            // "allineato" anche dopo il passaggio a MySQL
            return self::esito(false, self::MOTIVO_DRIVER);
        }

        // Pacchetto nuovo senza migrate (caricato via FTP): creare adesso le
        // tabelle e le colonne delle migration in sospeso farebbe fallire
        // quelle migration al primo migrate (tabella o colonna già
        // esistente). Niente marcatore: si riprova dopo il migrate. Il
        // controllo legge tutti i file delle migration: l'esito negativo resta
        // in cache per un minuto, così fino al migrate non lo ripete ogni richiesta
        if ($this->migrationInSospesoRecenti()) {
            return self::esito(false, self::MOTIVO_MIGRATION);
        }

        return $this->conLock(function (Connection $db): ?array {
            if (! $this->versioneCambiata() || $this->migrationInSospeso() !== []) {
                return null;
            }

            $esito = $this->allineaSenzaLock($db);
            $this->scriviMarcatore($esito);
            self::registra($esito, 'primo caricamento dopo l\'aggiornamento');

            return $esito;
        });
    }

    /** Chiave della cache con l'esito "migration in sospeso" della versione installata. */
    public static function chiaveCacheMigrationInSospeso(): string
    {
        return 'schema:migration-in-sospeso:'.self::versioneApp();
    }

    /**
     * migrationInSospeso() con l'esito positivo ricordato per un minuto
     * (dimenticato a ogni migrate, vedi AppServiceProvider). Una cache non
     * disponibile, per esempio senza la tabella della cache, fa solo
     * ripetere il controllo.
     */
    private function migrationInSospesoRecenti(): bool
    {
        $chiave = self::chiaveCacheMigrationInSospeso();
        try {
            if (Cache::get($chiave) === true) {
                return true;
            }
        } catch (\Throwable) {
        }

        if ($this->migrationInSospeso() === []) {
            return false;
        }

        try {
            Cache::put($chiave, true, 60);
        } catch (\Throwable) {
        }

        return true;
    }

    /** Il marcatore manca o è di una versione diversa da quella installata? */
    public function versioneCambiata(): bool
    {
        return ($this->marcatore()['versione'] ?? null) !== self::versioneApp();
    }

    /**
     * Contenuto del marcatore così come è sul disco (non validato: chi lo
     * legge controlla le chiavi).
     *
     * @return array<string, mixed>|null
     */
    public function marcatore(): ?array
    {
        $file = self::fileMarcatore();
        if (! is_file($file)) {
            return null;
        }

        $dati = json_decode((string) @file_get_contents($file), true);

        return is_array($dati) ? $dati : null;
    }

    /** @param  Esito  $esito */
    public function scriviMarcatore(array $esito): void
    {
        $file = self::fileMarcatore();
        File::ensureDirectoryExists(dirname($file));
        $tmp = $file.'.'.Str::random(8).'.tmp';
        File::put($tmp, (string) json_encode([
            'versione' => self::versioneApp(),
            'data' => now()->toIso8601String(),
            'esito' => $esito,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        @rename($tmp, $file) || @unlink($tmp);
    }

    public static function fileMarcatore(): string
    {
        return storage_path('app/schema-allineato.json');
    }

    public static function versioneApp(): string
    {
        $file = base_path('VERSION');
        $v = is_file($file) ? trim((string) file_get_contents($file)) : '';

        return $v !== '' ? $v : (string) config('update.version', '0.1.0');
    }

    /** @param  Esito  $esito */
    public static function registra(array $esito, string $contesto): void
    {
        $dettaglio = ['contesto' => $contesto] + $esito;

        if (! $esito['eseguito'] || $esito['errori'] !== []) {
            Log::warning('Allineamento schema: '.($esito['motivo'] ?? count($esito['errori']).' errori'), $dettaglio);

            return;
        }

        Log::info(sprintf('Allineamento schema: %d tabelle e %d colonne aggiunte', count($esito['tabelle_aggiunte']), count($esito['colonne_aggiunte'])), $dettaglio);
    }

    /**
     * Esegue $azione con GET_LOCK('<db>_allinea_schema', 0) sulla connessione
     * di default (MySQL/MariaDB). null se il lock è occupato: l'azione non gira.
     *
     * @template T
     *
     * @param  callable(Connection): T  $azione
     * @return T|null
     */
    private function conLock(callable $azione): mixed
    {
        $db = DB::connection();
        $nome = self::nomeLock($db);
        if ((int) $db->scalar('SELECT GET_LOCK(?, 0)', [$nome]) !== 1) {
            return null;
        }

        try {
            return $azione($db);
        } finally {
            try {
                $db->select('SELECT RELEASE_LOCK(?)', [$nome]);
            } catch (\Throwable) {
                // Il lock si libera comunque alla chiusura della connessione
            }
        }
    }

    public static function nomeLock(Connection $db): string
    {
        // I nomi di GET_LOCK sono lunghi al massimo 64 caratteri
        return Str::limit($db->getDatabaseName(), 64 - strlen('_allinea_schema'), '').'_allinea_schema';
    }

    /**
     * @return Esito
     */
    private function allineaSenzaLock(Connection $db, ?string $sql = null): array
    {
        if ($sql === null) {
            $file = (string) config('installer.schema_file');
            if (! is_file($file)) {
                return self::esito(false, 'File dello schema non trovato: '.str_replace(base_path().'/', '', $file));
            }
            $sql = (string) file_get_contents($file);
        }

        try {
            $definizioni = SchemaSql::definizioni($sql);
        } catch (\Throwable $e) {
            return self::esito(false, 'schema.sql non leggibile: '.$e->getMessage());
        }

        $nomeDb = $db->getDatabaseName();
        $presenti = [];
        foreach ($db->select('SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME, ORDINAL_POSITION', [$nomeDb]) as $r) {
            $presenti[strtolower((string) $r->t)][strtolower((string) $r->c)] = true;
        }
        foreach ($db->select('SELECT TABLE_NAME AS t FROM information_schema.TABLES WHERE TABLE_SCHEMA = ?', [$nomeDb]) as $r) {
            $presenti[strtolower((string) $r->t)] ??= [];
        }

        // Un database non installato (nessun registro delle migration) non si
        // "allinea": lo schema intero lo crea l'installer
        if (! isset($presenti['migrations'])) {
            return self::esito(false, 'Database non installato (manca la tabella migrations): niente da allineare.');
        }

        $tabelleAggiunte = [];
        $colonneAggiunte = [];
        $indiciNonApplicati = [];
        $errori = [];

        // Le tabelle mancanti possono avere foreign key verso altre mancanti
        $db->statement('SET FOREIGN_KEY_CHECKS = 0');
        try {
            foreach ($definizioni as $tabella => $def) {
                if (! isset($presenti[$tabella])) {
                    try {
                        $db->unprepared($def['create']);
                        $tabelleAggiunte[] = $tabella;
                    } catch (\Throwable $e) {
                        $errori[] = sprintf('CREATE TABLE `%s`: %s', $tabella, self::messaggio($e));
                    }

                    continue;
                }

                $precedente = null;
                foreach ($def['colonne'] as $colonna => $definizione) {
                    if (! isset($presenti[$tabella][$colonna])) {
                        $posizione = $precedente === null ? ' FIRST' : ' AFTER `'.str_replace('`', '``', $precedente).'`';
                        try {
                            $db->statement(sprintf(
                                'ALTER TABLE `%s` ADD COLUMN `%s` %s%s',
                                str_replace('`', '``', $tabella),
                                str_replace('`', '``', $colonna),
                                $definizione,
                                $posizione,
                            ));
                            $colonneAggiunte[] = $tabella.'.'.$colonna;
                            foreach (SchemaSql::indiciDellaColonna($def['indici'], $colonna) as $indice) {
                                $indiciNonApplicati[] = $tabella.': '.$indice;
                            }
                            $presenti[$tabella][$colonna] = true;
                        } catch (\Throwable $e) {
                            $errori[] = sprintf('ALTER TABLE `%s` ADD COLUMN `%s`: %s', $tabella, $colonna, self::messaggio($e));
                        }
                    }
                    if (isset($presenti[$tabella][$colonna])) {
                        $precedente = $colonna;
                    }
                }
            }
        } finally {
            $db->statement('SET FOREIGN_KEY_CHECKS = 1');
        }

        return [
            'eseguito' => true,
            'lock_occupato' => false,
            'motivo' => null,
            'tabelle_aggiunte' => $tabelleAggiunte,
            'colonne_aggiunte' => $colonneAggiunte,
            // Un indice su più colonne aggiunte compare una volta sola
            'indici_non_applicati' => array_values(array_unique($indiciNonApplicati)),
            'errori' => $errori,
        ];
    }

    /** @return Esito */
    private static function esito(bool $eseguito, ?string $motivo): array
    {
        return ['eseguito' => $eseguito, 'lock_occupato' => false, 'motivo' => $motivo, 'tabelle_aggiunte' => [], 'colonne_aggiunte' => [], 'indici_non_applicati' => [], 'errori' => []];
    }

    private static function messaggio(\Throwable $e): string
    {
        // Il QueryException include l'istruzione intera: basta l'errore del server
        return Str::limit($e->getPrevious()?->getMessage() ?? $e->getMessage(), 300);
    }
}
