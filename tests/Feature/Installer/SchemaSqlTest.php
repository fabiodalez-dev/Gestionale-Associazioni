<?php

namespace Tests\Feature\Installer;

use App\Services\Installer\InstallerService;
use App\Services\Installer\SchemaSql;
use RuntimeException;
use Tests\TestCase;

/**
 * Lo schema SQL dell'installer (database/installer/schema.sql): parsing del
 * dump e, soprattutto, allineamento con le migration del progetto.
 */
class SchemaSqlTest extends TestCase
{
    public function test_il_file_schema_esiste_ed_e_allineato_alle_migration(): void
    {
        $file = base_path('database/installer/schema.sql');
        $this->assertFileExists($file, 'Manca database/installer/schema.sql: esegui "php artisan installer:genera-schema".');

        $sql = (string) file_get_contents($file);

        $this->assertSame(
            SchemaSql::migrazioniDelProgetto(database_path('migrations')),
            SchemaSql::migrazioni($sql),
            'database/installer/schema.sql è indietro rispetto a database/migrations: rigeneralo con "php artisan installer:genera-schema".'
        );

        $tabelle = SchemaSql::tabelle($sql);
        foreach (['migrations', 'utenti', 'associazioni', 'roles', 'permissions', 'cache', 'jobs', 'sessions'] as $attesa) {
            $this->assertContains($attesa, $tabelle);
        }

        $istruzioni = SchemaSql::istruzioni($sql);
        $this->assertSame('SET NAMES utf8mb4;', $istruzioni[0]);
        $this->assertSame('SET FOREIGN_KEY_CHECKS = 0;', $istruzioni[1]);
        $this->assertSame('SET FOREIGN_KEY_CHECKS = 1;', end($istruzioni));
        // Niente dati applicativi nel dump: solo struttura + registro migration
        foreach ($istruzioni as $i) {
            if (preg_match('/^INSERT\s+INTO/i', $i)) {
                $this->assertMatchesRegularExpression('/^INSERT\s+INTO\s+`migrations`/', $i);
            }
        }
        // Dump deterministico: nessun contatore AUTO_INCREMENT del server
        $this->assertStringNotContainsString('AUTO_INCREMENT=', $sql);

        // Ogni istruzione è di un tipo atteso e bilanciata (apici e parentesi):
        // una divisione sbagliata del dump produrrebbe frammenti sbilanciati
        $attesi = ['SET' => 0, 'DROP TABLE IF EXISTS' => 0, 'CREATE TABLE' => 0, 'INSERT INTO' => 0];
        foreach ($istruzioni as $i) {
            $tipo = null;
            foreach (array_keys($attesi) as $prefisso) {
                if (str_starts_with($i, $prefisso)) {
                    $tipo = $prefisso;
                    break;
                }
            }
            $this->assertNotNull($tipo, 'Istruzione di tipo inatteso: '.substr($i, 0, 60));
            $attesi[$tipo]++;
            $this->assertSame(0, substr_count($i, "'") % 2, 'Apici sbilanciati in: '.substr($i, 0, 60));
            $this->assertSame(substr_count($i, '('), substr_count($i, ')'), 'Parentesi sbilanciate in: '.substr($i, 0, 60));
        }
        $this->assertSame(count($tabelle), $attesi['CREATE TABLE']);
        $this->assertSame(count($tabelle), $attesi['DROP TABLE IF EXISTS']);
        $this->assertSame(1, $attesi['INSERT INTO']);
        $this->assertSame(3, $attesi['SET']);
    }

    public function test_versione_minima_del_server(): void
    {
        $installer = app(InstallerService::class);

        $this->assertNull($installer->versioneServerTroppoVecchia('9.6.0'));
        $this->assertNull($installer->versioneServerTroppoVecchia('8.0.36-0ubuntu0.22.04.1'));
        $this->assertNull($installer->versioneServerTroppoVecchia('5.7.44'));
        $this->assertNull($installer->versioneServerTroppoVecchia('10.6.18-MariaDB-0ubuntu0.22.04.1'));
        $this->assertNull($installer->versioneServerTroppoVecchia('12.3.2-MariaDB'));

        $this->assertStringContainsString('MySQL 5.7.8', (string) $installer->versioneServerTroppoVecchia('5.6.51'));
        $this->assertStringContainsString('MariaDB 10.2.7', (string) $installer->versioneServerTroppoVecchia('10.1.48-MariaDB'));
    }

    public function test_istruzioni_divide_sul_punto_e_virgola_a_fine_riga_e_ignora_i_commenti(): void
    {
        $sql = "-- commento\n\nSET NAMES utf8mb4;\nCREATE TABLE `a` (\n  `x` varchar(10) COMMENT 'punto; e virgola',\n  `y` int\n);\n\nINSERT INTO `migrations` (`migration`, `batch`) VALUES\n('m1', 1),\n('m2', 1);\n";

        $istruzioni = SchemaSql::istruzioni($sql);

        $this->assertCount(3, $istruzioni);
        $this->assertSame('SET NAMES utf8mb4;', $istruzioni[0]);
        $this->assertStringStartsWith('CREATE TABLE `a`', $istruzioni[1]);
        $this->assertStringContainsString("COMMENT 'punto; e virgola'", $istruzioni[1]);
        $this->assertStringStartsWith('INSERT INTO `migrations`', $istruzioni[2]);
    }

    public function test_istruzioni_rifiuta_un_file_troncato(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('incompleta');

        SchemaSql::istruzioni("SET NAMES utf8mb4;\nCREATE TABLE `a` (\n  `x` int\n");
    }

    public function test_tabelle_legge_nomi_con_e_senza_backtick(): void
    {
        $sql = "CREATE TABLE `zeta` (`id` int);\nCREATE TABLE IF NOT EXISTS alfa (`id` int);\ncreate table `Beta` (`id` int);\n";

        $this->assertSame(['alfa', 'beta', 'zeta'], SchemaSql::tabelle($sql));
    }

    public function test_tabelle_rifiuta_duplicati_e_dump_senza_tabelle(): void
    {
        try {
            SchemaSql::tabelle("CREATE TABLE `a` (`id` int);\nCREATE TABLE `a` (`id` int);");
            $this->fail('Attesa eccezione per duplicati');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('duplicate', $e->getMessage());
        }

        $this->expectException(RuntimeException::class);
        SchemaSql::tabelle('SET NAMES utf8mb4;');
    }

    public function test_migrazioni_legge_le_righe_dell_insert(): void
    {
        $sql = "CREATE TABLE `migrations` (`id` int);\nINSERT INTO `migrations` (`migration`, `batch`) VALUES\n('2026_01_01_000001_b', 1),\n('2026_01_01_000000_a', 1);\n";

        $this->assertSame(['2026_01_01_000000_a', '2026_01_01_000001_b'], SchemaSql::migrazioni($sql));
    }

    public function test_migrazioni_rifiuta_un_dump_senza_registro(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('migrations');

        SchemaSql::migrazioni('CREATE TABLE `migrations` (`id` int);');
    }

    public function test_definizioni_del_vero_schema_coprono_ogni_tabella_con_le_sue_colonne(): void
    {
        $sql = (string) file_get_contents(base_path('database/installer/schema.sql'));

        $definizioni = SchemaSql::definizioni($sql);

        $this->assertSame(SchemaSql::tabelle($sql), collect(array_keys($definizioni))->sort()->values()->all());

        $accessi = $definizioni['accessi'];
        $this->assertStringStartsWith('DROP TABLE', SchemaSql::istruzioni($sql)[2]);
        $this->assertStringStartsWith('CREATE TABLE `accessi` (', $accessi['create']);
        $this->assertStringEndsWith(';', $accessi['create']);
        $this->assertSame('char(36) COLLATE utf8mb4_unicode_ci NOT NULL', $accessi['colonne']['id']);
        $this->assertSame('varchar(45) COLLATE utf8mb4_unicode_ci DEFAULT NULL', $accessi['colonne']['ip']);
        // Nell'ordine del dump, senza indici né vincoli
        $this->assertSame('id', array_key_first($accessi['colonne']));
        foreach ($definizioni as $tabella => $def) {
            $this->assertNotEmpty($def['colonne'], $tabella);
            foreach ($def['colonne'] as $colonna => $definizione) {
                // Una riga di indice o vincolo avrebbe un elenco di colonne o REFERENCES
                $this->assertDoesNotMatchRegularExpression('/^\(|\bREFERENCES\b/i', $definizione, "$tabella.$colonna");
                $this->assertDoesNotMatchRegularExpression('/,$/', $definizione, "$tabella.$colonna");
            }
        }
        $this->assertArrayHasKey('ruolo', $definizioni['utenti']['colonne']);
        // Una colonna che si chiama come una parola chiave resta una colonna
        $this->assertArrayHasKey('key', $definizioni['cache']['colonne']);
    }

    public function test_definizioni_escludono_indici_e_vincoli(): void
    {
        $sql = <<<'SQL'
            CREATE TABLE `t` (
              `id` bigint unsigned NOT NULL AUTO_INCREMENT,
              `nome` varchar(10) NOT NULL DEFAULT 'a,b',
              PRIMARY KEY (`id`),
              UNIQUE KEY `t_nome_unique` (`nome`),
              KEY `t_k` (`nome`),
              CONSTRAINT `t_fk` FOREIGN KEY (`id`) REFERENCES `x` (`id`)
            ) ENGINE=InnoDB;
            SQL;

        $this->assertSame(['t' => [
            'create' => trim($sql),
            'colonne' => [
                'id' => 'bigint unsigned NOT NULL AUTO_INCREMENT',
                'nome' => "varchar(10) NOT NULL DEFAULT 'a,b'",
            ],
            'indici' => [
                'PRIMARY KEY (`id`)',
                'UNIQUE KEY `t_nome_unique` (`nome`)',
                'KEY `t_k` (`nome`)',
                'CONSTRAINT `t_fk` FOREIGN KEY (`id`) REFERENCES `x` (`id`)',
            ],
        ]], SchemaSql::definizioni($sql));
    }

    public function test_indici_della_colonna_guardano_solo_l_elenco_delle_colonne(): void
    {
        $indici = [
            'PRIMARY KEY (`id`)',
            'UNIQUE KEY `nome` (`codice`)',
            'KEY `t_k` (`nome`(191),`data`)',
            'CONSTRAINT `t_fk` FOREIGN KEY (`socio_id`) REFERENCES `nome` (`id`)',
        ];

        $this->assertSame(['KEY `t_k` (`nome`(191),`data`)'], SchemaSql::indiciDellaColonna($indici, 'nome'));
        $this->assertSame(['CONSTRAINT `t_fk` FOREIGN KEY (`socio_id`) REFERENCES `nome` (`id`)'], SchemaSql::indiciDellaColonna($indici, 'SOCIO_ID'));
        $this->assertSame(['PRIMARY KEY (`id`)'], SchemaSql::indiciDellaColonna($indici, 'id'));
        $this->assertSame([], SchemaSql::indiciDellaColonna($indici, 'note'));
    }

    public function test_definizioni_rifiuta_righe_non_riconosciute(): void
    {
        $this->expectException(RuntimeException::class);

        SchemaSql::definizioni("CREATE TABLE `t` (\n  `id` int,\n  strano qui\n) ENGINE=InnoDB;");
    }

    public function test_installa_schema_fallisce_chiaramente_se_il_file_manca(): void
    {
        config(['installer.schema_file' => sys_get_temp_dir().'/schema-inesistente-'.uniqid().'.sql']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('installer:genera-schema');

        app(InstallerService::class)->installaSchema([
            'host' => '127.0.0.1', 'port' => 3306, 'database' => 'x', 'username' => 'x', 'password' => '',
        ]);
    }
}
