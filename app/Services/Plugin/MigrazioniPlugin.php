<?php

namespace App\Services\Plugin;

use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Migrations\DatabaseMigrationRepository;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Filesystem\Filesystem;

/**
 * Migration dei plugin, con un registro a parte. In quello del programma
 * cambierebbero l'ultima migration, con cui si confrontano gli archivi
 * dell'associazione, e due plugin non potrebbero avere un file con lo stesso nome.
 */
class MigrazioniPlugin
{
    public const TABELLA = 'plugin_migrations';

    public function __construct(private readonly ConnectionResolverInterface $db, private readonly Filesystem $file) {}

    public function cartella(Manifesto $plugin): string
    {
        return $plugin->cartella.'/database/migrations';
    }

    public function esegui(Manifesto $plugin): void
    {
        if (glob($this->cartella($plugin).'/*.php') === []) {
            return;
        }
        $registro = new class($this->db, self::TABELLA, $plugin->nome.'/') extends DatabaseMigrationRepository
        {
            public function __construct(ConnectionResolverInterface $db, string $tabella, private readonly string $prefisso)
            {
                parent::__construct($db, $tabella);
            }

            public function getRan()
            {
                return array_values(array_map(
                    fn (string $m): string => substr($m, strlen($this->prefisso)),
                    array_filter(parent::getRan(), fn (string $m): bool => str_starts_with($m, $this->prefisso)),
                ));
            }

            public function log($file, $batch)
            {
                parent::log($this->prefisso.$file, $batch);
            }
        };
        if (! $registro->repositoryExists()) {
            $registro->createRepository();
        }
        (new Migrator($registro, $this->db, $this->file))->run([$this->cartella($plugin)]);
    }
}
