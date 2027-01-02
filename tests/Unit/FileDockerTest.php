<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * I file di Docker restano d'accordo con l'app (#472). Che l'immagine funzioni
 * lo prova .github/prova-docker.sh nella CI.
 */
class FileDockerTest extends TestCase
{
    private static function leggi(string $file): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2).'/'.$file);
    }

    public function test_dopo_un_cambio_di_immagine_si_fanno_i_passi_dell_aggiornamento_in_app(): void
    {
        $servizio = self::leggi('app/Services/Update/UpdateService.php');
        $metodo = substr($servizio, (int) strpos($servizio, 'protected function postInstallazione'));
        preg_match_all("/artisanSeparato\(\['([a-z:-]+)'/", substr($metodo, 0, (int) strpos($metodo, "\n    }\n")), $attesi);
        preg_match_all('/^(?:php artisan|prova) ([a-z:-]+)/m', self::leggi('docker/aggiorna-database.sh'), $fatti);

        // Nell'immagine non ci sono cache da svuotare e public/storage c'è già
        $this->assertSame(array_values(array_diff($attesi[1], ['optimize:clear', 'storage:link'])), $fatti[1]);
    }

    /** @return array<string, array{string}> */
    public static function mai(): array
    {
        return array_map(fn (string $voce): array => [$voce], array_combine($v = ['.env', '.env.*', 'storage', '.git', 'node_modules', 'vendor', 'tests', 'auth.json', 'plugins/*', 'database/*.sqlite'], $v));
    }

    #[DataProvider('mai')]
    public function test_dati_e_segreti_restano_fuori_dall_immagine(string $voce): void
    {
        $this->assertContains($voce, explode("\n", self::leggi('.dockerignore')));
    }

    public function test_l_immagine_gira_senza_root_e_con_l_aggiornamento_in_app_spento(): void
    {
        $dockerfile = self::leggi('Dockerfile');
        $this->assertStringContainsString("\nUSER www-data\n", $dockerfile);
        foreach (['UPDATE_SELF_ENABLED=false', 'UPDATE_IMMAGINE=ghcr.io/', 'INSTALLER_ENABLED=false', 'LOG_STACK=stderr,daily', 'APP_DEBUG=false', 'AUTO_MIGRATE=false'] as $valore) {
            $this->assertStringContainsString($valore, $dockerfile);
        }
        // Immagini di partenza fissate: la stessa versione si ricostruisce uguale
        preg_match_all('/^FROM (?:--platform=\S+ )?(\S+)/m', $dockerfile, $basi);
        $this->assertCount(3, $basi[1]);
        foreach ($basi[1] as $base) {
            $this->assertMatchesRegularExpression('/@sha256:[0-9a-f]{64}$/', $base);
        }
    }

    /** Un database esterno si sceglie dal .env: il compose non deve vincere sui suoi valori. */
    public function test_il_database_si_puo_cambiare_dal_env(): void
    {
        $compose = self::leggi('docker-compose.yml');
        foreach (['DB_HOST' => 'database', 'DB_PORT' => '3306', 'DB_DATABASE' => 'gestionale', 'DB_USERNAME' => 'gestionale'] as $chiave => $predefinito) {
            $this->assertStringContainsString("    {$chiave}: \${{$chiave}:-{$predefinito}}\n", $compose);
        }
        $this->assertStringContainsString('MARIADB_USER: ${DB_USERNAME:-gestionale}', $compose);
        $this->assertStringContainsString('MARIADB_DATABASE: ${DB_DATABASE:-gestionale}', $compose);
    }

    /** I comandi scritti per chi arriva da un hosting sono quelli provati in CI sull'immagine vera. */
    public function test_la_procedura_di_ripristino_e_quella_provata(): void
    {
        $guida = self::leggi('docs/DOCKER.md');
        $prova = self::leggi('.github/prova-docker.sh');
        foreach (["exec -T app sh -c 'd=storage/app/private/importa-associazione; mkdir -p \"\$d\" && tar -C \"\$d\" -xf -'", 'exec mariadb -u"$MARIADB_USER" -p"$MARIADB_PASSWORD" "$MARIADB_DATABASE"', 'exec -T app tar -C storage/app -xf -', 'aggiorna-database'] as $comando) {
            $this->assertStringContainsString($comando, $guida);
            $this->assertStringContainsString($comando, $prova);
        }
        // Il nome fisso nel compose fa condividere i volumi a due cartelle: una prova ne vuole uno suo
        $this->assertStringContainsString("\nname: gestionale\n", self::leggi('docker-compose.yml'));
        $this->assertStringContainsString("\nCOMPOSE_PROJECT_NAME=gestionale-prova\n", $guida);
    }

    /** Backup e stampe possono avere più memoria delle pagine; senza scrivere niente resta quella di prima. */
    public function test_la_memoria_di_php_si_sceglie_dal_env(): void
    {
        $this->assertStringContainsString("\nmemory_limit = \${PHP_MEMORY_LIMIT}\n", self::leggi('docker/php.ini'));
        $this->assertStringContainsString("\n    PHP_MEMORY_LIMIT=256M\n", self::leggi('Dockerfile'));
        $compose = self::leggi('docker-compose.yml');
        // «:-» vale anche per una variabile lasciata vuota, che PHP rifiuterebbe
        $this->assertSame(1, substr_count($compose, "\n    PHP_MEMORY_LIMIT: \${PHP_MEMORY_LIMIT:-256M}\n"));
        $this->assertSame(1, substr_count($compose, "\n      PHP_MEMORY_LIMIT: \${PHP_MEMORY_LIMIT_LAVORI:-\${PHP_MEMORY_LIMIT:-256M}}\n"));
        $this->assertSame(1, substr_count($compose, 'environment: &ambiente_lavori'));
        $this->assertSame(1, substr_count($compose, 'environment: *ambiente_lavori'));
    }

    /** L'app riconosce l'HTTPS dall'indirizzo del proxy: se Apache lo sostituisse, i link firmati darebbero 403. */
    public function test_apache_scrive_l_indirizzo_del_visitatore_senza_cambiare_quello_del_proxy(): void
    {
        $apache = self::leggi('docker/apache.conf');
        $this->assertMatchesRegularExpression('/LogFormat ".+%\{X-Forwarded-For\}i\\\\"" gestionale\n\s+CustomLog \/dev\/stdout gestionale\n/', $apache);
        $this->assertStringNotContainsString('RemoteIPHeader', $apache);
        $this->assertDoesNotMatchRegularExpression('/a2enmod[^\n]*remoteip/', self::leggi('Dockerfile'));
    }

    /** Il tag creato da una Action non ne fa partire altre: l'immagine va chiesta. */
    public function test_anche_la_versione_pubblicata_a_mano_ha_la_sua_immagine(): void
    {
        $this->assertStringContainsString('gh workflow run docker.yml --ref "$TAG"', self::leggi('.github/workflows/release.yml'));
    }

    public function test_il_modello_del_env_ha_le_variabili_obbligatorie_e_nessun_segreto(): void
    {
        $modello = self::leggi('docker/esempio.env');
        foreach (['APP_KEY', 'DB_PASSWORD', 'BACKUP_ARCHIVE_PASSWORD', 'MAIL_PASSWORD', 'TRUSTED_PROXIES'] as $chiave) {
            $this->assertMatchesRegularExpression('/^'.$chiave.'=$/m', $modello);
        }
        foreach (['APP_URL', 'VERSIONE', 'TZ', 'AUTO_MIGRATE'] as $chiave) {
            $this->assertMatchesRegularExpression('/^'.$chiave.'=\S/m', $modello);
        }
        // Chi scarica il modello installa l'ultima versione, non una vecchia
        $this->assertStringContainsString("\nVERSIONE=v".trim(self::leggi('VERSION'))."\n", $modello);
        // Il pacchetto per gli hosting non li contiene: lì non servono
        foreach (['/docker/', '/Dockerfile', '/.dockerignore', '/docker-compose.yml'] as $voce) {
            $this->assertContains($voce, explode("\n", self::leggi('bin/release-exclude.txt')));
        }
    }
}
