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
    private function binario(?string $configurato, string $sapi, array $esistenti = [], string|false $finder = false): BinarioPhpCli
    {
        return new BinarioPhpCli(
            configurato: $configurato,
            sapi: $sapi,
            binario: $sapi === 'cli' ? '/usr/bin/php8.5' : '/usr/sbin/php-fpm8.5',
            bindir: '/usr/bin',
            versione: '8.5',
            eseguibile: fn (string $p) => in_array($p, $esistenti, true),
            finder: fn () => $finder,
        );
    }

    public function test_la_variabile_configurata_vince_sempre(): void
    {
        $b = $this->binario('/opt/php85/bin/php', 'fpm-fcgi', ['/opt/php85/bin/php', '/usr/bin/php8.5']);

        $this->assertSame('/opt/php85/bin/php', $b->trova());
    }

    public function test_variabile_configurata_ma_inesistente_non_ripiega(): void
    {
        $b = $this->binario('/sbagliato/php', 'fpm-fcgi', ['/usr/bin/php8.5']);

        $this->assertNull($b->trova());
    }

    public function test_da_cli_usa_php_binary(): void
    {
        $this->assertSame('/usr/bin/php8.5', $this->binario(null, 'cli')->trova());
    }

    public function test_sotto_fpm_preferisce_il_binario_della_stessa_versione(): void
    {
        $b = $this->binario(null, 'fpm-fcgi', ['/usr/bin/php8.5', '/usr/bin/php'], '/usr/bin/php');

        $this->assertSame('/usr/bin/php8.5', $b->trova());
    }

    public function test_sotto_fpm_senza_binario_versionato_usa_il_finder(): void
    {
        $b = $this->binario(null, 'fpm-fcgi', [], '/usr/local/bin/php');

        $this->assertSame('/usr/local/bin/php', $b->trova());
    }

    public function test_sotto_fpm_scarta_un_finder_che_rimanda_php_fpm(): void
    {
        $this->assertNull($this->binario(null, 'fpm-fcgi', [], '/usr/sbin/php-fpm8.5')->trova());
    }

    public function test_sotto_fpm_senza_nulla_restituisce_null(): void
    {
        $this->assertNull($this->binario(null, 'fpm-fcgi')->trova());
    }
}
