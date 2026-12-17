<?php

namespace Tests\Unit\Services\Update;

use App\Services\Update\BinarioPhpCli;
use PHPUnit\Framework\TestCase;

/**
 * Scelta dell'eseguibile PHP CLI per i comandi artisan dell'updater (#85):
 * sotto PHP-FPM PHP_BINARY è php-fpm e non può eseguire artisan.
 */
class BinarioPhpCliTest extends TestCase
{
    /**
     * @param  list<string>  $esistenti
     * @param  array<string, string>  $versioni  versione riportata da ogni binario (assente = non risponde)
     */
    private function binario(?string $configurato, string $sapi, array $esistenti = [], string|false $finder = false, array $versioni = []): BinarioPhpCli
    {
        return new BinarioPhpCli(
            configurato: $configurato,
            sapi: $sapi,
            binario: $sapi === 'cli' ? '/usr/bin/php8.5' : '/usr/sbin/php-fpm8.5',
            bindir: '/usr/bin',
            versione: '8.5',
            eseguibile: fn (string $p) => in_array($p, $esistenti, true),
            finder: fn () => $finder,
            versioneMinima: '8.4.1',
            versioneDi: fn (string $p) => $versioni[$p] ?? null,
            openBasedir: '',
        );
    }

    public function test_sotto_fpm_la_variabile_configurata_vince(): void
    {
        $b = $this->binario('/opt/php85/bin/php', 'fpm-fcgi', ['/opt/php85/bin/php', '/usr/bin/php8.5'], versioni: ['/opt/php85/bin/php' => '8.5.1', '/usr/bin/php8.5' => '8.5.1']);

        $this->assertSame('/opt/php85/bin/php', $b->trova());
    }

    public function test_variabile_configurata_ma_inesistente_non_ripiega(): void
    {
        $b = $this->binario('/sbagliato/php', 'fpm-fcgi', ['/usr/bin/php8.5'], versioni: ['/usr/bin/php8.5' => '8.5.1']);

        $this->assertNull($b->trova());
        $this->assertStringContainsString('/sbagliato/php', (string) $b->errore());
    }

    public function test_variabile_configurata_con_versione_vecchia_rifiutata(): void
    {
        $b = $this->binario('/usr/bin/php8.2', 'fpm-fcgi', ['/usr/bin/php8.2'], versioni: ['/usr/bin/php8.2' => '8.2.20']);

        $this->assertNull($b->trova());
        $this->assertStringContainsString('8.2.20', (string) $b->errore());
    }

    public function test_da_cli_usa_php_binary_anche_con_variabile_sbagliata(): void
    {
        $this->assertSame('/usr/bin/php8.5', $this->binario(null, 'cli')->trova());
        $this->assertSame('/usr/bin/php8.5', $this->binario('/sbagliato/php', 'cli')->trova());
    }

    public function test_sotto_fpm_preferisce_il_binario_della_stessa_versione(): void
    {
        $b = $this->binario(null, 'fpm-fcgi', ['/usr/bin/php8.5', '/usr/bin/php'], '/usr/bin/php', ['/usr/bin/php8.5' => '8.5.1', '/usr/bin/php' => '8.2.20']);

        $this->assertSame('/usr/bin/php8.5', $b->trova());
    }

    public function test_sotto_fpm_senza_binario_versionato_usa_il_finder(): void
    {
        $b = $this->binario(null, 'fpm-fcgi', [], '/usr/local/bin/php', ['/usr/local/bin/php' => '8.4.5']);

        $this->assertSame('/usr/local/bin/php', $b->trova());
    }

    public function test_sotto_fpm_il_finder_con_versione_vecchia_viene_rifiutato(): void
    {
        $b = $this->binario(null, 'fpm-fcgi', [], '/usr/bin/php', ['/usr/bin/php' => '8.2.20']);

        $this->assertNull($b->trova());
        $this->assertStringContainsString('serve almeno 8.4.1', (string) $b->errore());
    }

    public function test_sotto_fpm_scarta_un_finder_che_rimanda_php_fpm(): void
    {
        $this->assertNull($this->binario(null, 'fpm-fcgi', [], '/usr/sbin/php-fpm8.5')->trova());
    }

    public function test_sotto_fpm_senza_nulla_restituisce_null(): void
    {
        $b = $this->binario(null, 'fpm-fcgi');

        $this->assertNull($b->trova());
        $this->assertSame('non trovato', $b->errore());
    }

    public function test_avvisi_d_avvio_prima_della_versione_non_la_nascondono(): void
    {
        $script = tempnam(sys_get_temp_dir(), 'php');
        file_put_contents($script, "#!/bin/sh\necho 'PHP Warning:  Module \"zip\" is already loaded in Unknown on line 0'\necho '8.4.7'\n");
        chmod($script, 0755);

        try {
            $b = new BinarioPhpCli(configurato: $script, sapi: 'fpm-fcgi', versioneMinima: '8.4.1');
            $this->assertSame($script, $b->trova());
        } finally {
            @unlink($script);
        }
    }

    public function test_con_open_basedir_il_binario_configurato_si_prova_eseguendolo(): void
    {
        $b = new BinarioPhpCli(
            configurato: '/usr/bin/php8.5',
            sapi: 'fpm-fcgi',
            eseguibile: fn () => false, // is_file() bloccato da open_basedir
            versioneMinima: '8.4.1',
            versioneDi: fn (string $p) => $p === '/usr/bin/php8.5' ? '8.5.1' : null,
            openBasedir: '/home/utente:/tmp',
        );

        $this->assertSame('/usr/bin/php8.5', $b->trova());
    }

    public function test_versione_letta_davvero_da_un_binario_reale(): void
    {
        $b = new BinarioPhpCli(configurato: PHP_BINARY, sapi: 'fpm-fcgi', versioneMinima: '8.0.0');

        $this->assertSame(PHP_BINARY, $b->trova());
    }
}
