<?php

namespace App\Services\Update;

use Closure;
use Symfony\Component\Process\PhpExecutableFinder;

/**
 * Trova l'eseguibile PHP da riga di comando con cui l'updater lancia
 * `php artisan …` in un processo separato.
 *
 * PHP_BINARY è il binario della SAPI in uso: dalla CLI è giusto, ma sotto
 * PHP-FPM punta a php-fpm8.x, che non sa eseguire artisan (issue #85).
 *
 * Ordine:
 *  1. config('update.php_binary') (UPDATE_PHP_BINARY nel .env), se impostato;
 *  2. PHP_BINARY se la SAPI è cli o phpdbg;
 *  3. il binario della stessa versione accanto a PHP_BINDIR (php8.5), prima
 *     di /usr/bin/php che spesso è un link di alternatives verso un'altra
 *     versione;
 *  4. PhpExecutableFinder di Symfony (PHP_PATH, PHP_BINDIR/php, PATH).
 *
 * Senza risultato restituisce null: il preflight lo segnala prima di
 * qualunque backup o copia.
 */
class BinarioPhpCli
{
    /**
     * @param  Closure(string): bool|null  $eseguibile  test di esistenza, sostituibile nei test
     * @param  Closure(): (string|false)|null  $finder  ripiego di Symfony, sostituibile nei test
     */
    public function __construct(
        private ?string $configurato = null,
        private string $sapi = PHP_SAPI,
        private string $binario = PHP_BINARY,
        private string $bindir = PHP_BINDIR,
        private string $versione = PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION,
        private ?Closure $eseguibile = null,
        private ?Closure $finder = null,
    ) {}

    public static function daConfig(): self
    {
        $valore = config('update.php_binary');

        return new self(is_string($valore) && trim($valore) !== '' ? trim($valore) : null);
    }

    public function trova(): ?string
    {
        if ($this->configurato !== null) {
            return $this->eseguibile($this->configurato) ? $this->configurato : null;
        }

        if (in_array($this->sapi, ['cli', 'phpdbg'], true) && $this->binario !== '') {
            return $this->binario;
        }

        $versionato = rtrim($this->bindir, '/').'/php'.$this->versione;
        if ($this->eseguibile($versionato)) {
            return $versionato;
        }

        $trovato = $this->finder !== null
            ? ($this->finder)()
            : (new PhpExecutableFinder)->find(false);

        // Il finder di Symfony sotto FPM può rimandare proprio php-fpm
        if (is_string($trovato) && $trovato !== '' && ! str_contains(basename($trovato), 'fpm')) {
            return $trovato;
        }

        return null;
    }

    private function eseguibile(string $percorso): bool
    {
        return $this->eseguibile !== null
            ? ($this->eseguibile)($percorso)
            : is_file($percorso) && is_executable($percorso);
    }
}
