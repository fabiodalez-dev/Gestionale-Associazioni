<?php

namespace App\Services\Update;

use Closure;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Trova l'eseguibile PHP da riga di comando con cui l'updater lancia
 * `php artisan …` in un processo separato.
 *
 * PHP_BINARY è il binario della SAPI in uso: dalla CLI è giusto, ma sotto
 * PHP-FPM punta a php-fpm8.x, che non sa eseguire artisan (issue #85).
 *
 * Ordine:
 *  1. PHP_BINARY se la SAPI è cli o phpdbg: è l'interprete già in uso, la
 *     cui versione è controllata dai requisiti; così `php artisan
 *     app:aggiorna` resta una via di recupero anche con UPDATE_PHP_BINARY
 *     sbagliato;
 *  2. config('update.php_binary') (UPDATE_PHP_BINARY nel .env), se impostato;
 *  3. il binario della stessa versione accanto a PHP_BINDIR (php8.5), prima
 *     di /usr/bin/php che spesso è un link di alternatives verso un'altra
 *     versione;
 *  4. PhpExecutableFinder di Symfony (PHP_PATH, PHP_BINDIR/php, PATH).
 *
 * Dal punto 2 in poi il candidato deve rispondere con una versione almeno
 * pari al minimo richiesto: senza, trova() restituisce null ed errore()
 * spiega il motivo, che il preflight mostra prima di qualunque backup o copia.
 */
class BinarioPhpCli
{
    private ?string $errore = null;

    /**
     * @param  Closure(string): bool|null  $eseguibile  test di esistenza, sostituibile nei test
     * @param  Closure(): (string|false)|null  $finder  ripiego di Symfony, sostituibile nei test
     * @param  Closure(string): ?string|null  $versioneDi  versione riportata dal binario, sostituibile nei test
     */
    public function __construct(
        private ?string $configurato = null,
        private string $sapi = PHP_SAPI,
        private string $binario = PHP_BINARY,
        private string $bindir = PHP_BINDIR,
        private string $versione = PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION,
        private ?Closure $eseguibile = null,
        private ?Closure $finder = null,
        private string $versioneMinima = '8.4.1',
        private ?Closure $versioneDi = null,
    ) {}

    public static function daConfig(): self
    {
        $valore = config('update.php_binary');

        return new self(
            configurato: is_string($valore) && trim($valore) !== '' ? trim($valore) : null,
            versioneMinima: (string) config('update.min_php', '8.4.1'),
        );
    }

    public function trova(): ?string
    {
        $this->errore = null;

        if (in_array($this->sapi, ['cli', 'phpdbg'], true) && $this->binario !== '') {
            return $this->binario;
        }

        if ($this->configurato !== null) {
            if (! $this->eseguibile($this->configurato)) {
                $this->errore = 'UPDATE_PHP_BINARY indica '.$this->configurato.', che non esiste o non è eseguibile';

                return null;
            }

            return $this->conVersioneValida($this->configurato, 'UPDATE_PHP_BINARY');
        }

        $versionato = rtrim($this->bindir, '/').'/php'.$this->versione;
        if ($this->eseguibile($versionato) && $this->conVersioneValida($versionato) !== null) {
            return $versionato;
        }

        $trovato = $this->finder !== null
            ? ($this->finder)()
            : (new PhpExecutableFinder)->find(false);

        // Il finder di Symfony sotto FPM può rimandare proprio php-fpm
        if (is_string($trovato) && $trovato !== '' && ! str_contains(basename($trovato), 'fpm')) {
            return $this->conVersioneValida($trovato);
        }

        $this->errore ??= 'non trovato';

        return null;
    }

    /** Motivo dell'ultimo trova() senza risultato. */
    public function errore(): ?string
    {
        return $this->errore;
    }

    private function conVersioneValida(string $percorso, ?string $origine = null): ?string
    {
        $versione = $this->versioneDi !== null ? ($this->versioneDi)($percorso) : $this->leggiVersione($percorso);

        if ($versione === null) {
            $this->errore = ($origine !== null ? $origine.': ' : '').$percorso.' non risponde come PHP da riga di comando';

            return null;
        }
        if (version_compare($versione, $this->versioneMinima, '<')) {
            $this->errore = ($origine !== null ? $origine.': ' : '').$percorso.' è PHP '.$versione.', serve almeno '.$this->versioneMinima;

            return null;
        }

        return $percorso;
    }

    private function leggiVersione(string $percorso): ?string
    {
        try {
            $processo = new Process([$percorso, '-r', 'echo PHP_VERSION;'], null, null, null, 10);
            $processo->run();
        } catch (\Throwable) {
            return null;
        }

        $versione = trim($processo->getOutput());

        return $processo->isSuccessful() && preg_match('/^\d+\.\d+\.\d+/', $versione) ? $versione : null;
    }

    private function eseguibile(string $percorso): bool
    {
        return $this->eseguibile !== null
            ? ($this->eseguibile)($percorso)
            : is_file($percorso) && is_executable($percorso);
    }
}
