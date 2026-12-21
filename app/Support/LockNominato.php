<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Lock con nome tra processi diversi, non bloccante: chi non lo ottiene
 * rinuncia subito invece di aspettare.
 *
 * Su MySQL/MariaDB usa GET_LOCK, che il server rilascia da solo se il
 * processo muore (niente lock orfani dopo un timeout di PHP-FPM). Su SQLite,
 * nei test e se GET_LOCK non risponde ripiega su Cache::lock, che scade dopo
 * $durataMassima secondi. In ogni caso il lock si rilascia in un finally.
 *
 * Nato per le attività programmate eseguite dal web (#68), riusabile per
 * gli altri lavori "alla prima richiesta" (#29).
 */
final class LockNominato
{
    /** GET_LOCK accetta nomi fino a 64 caratteri. */
    private const LUNGHEZZA_MASSIMA = 64;

    /**
     * Esegue $lavoro se ottiene il lock $nome; altrimenti non fa nulla.
     *
     * @param  Closure(): void  $lavoro
     * @return bool false se il lock era già preso da un altro processo
     */
    public static function tenta(string $nome, Closure $lavoro, int $durataMassima = 600): bool
    {
        $nomeMysql = self::usaMysql() ? self::nomeMysql($nome) : null;

        if ($nomeMysql !== null) {
            $ottenuto = self::getLock($nomeMysql);
            if ($ottenuto === false) {
                return false;
            }
            if ($ottenuto === true) {
                try {
                    $lavoro();
                } finally {
                    self::releaseLock($nomeMysql);
                }

                return true;
            }
            // null: GET_LOCK non disponibile, si ripiega sulla cache
        }

        $lock = Cache::lock('lock-nominato:'.$nome, $durataMassima);
        if (! $lock->get()) {
            return false;
        }

        try {
            $lavoro();
        } finally {
            $lock->release();
        }

        return true;
    }

    private static function usaMysql(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }

    /**
     * Il lock di MySQL vale per tutto il server: il nome del database lo
     * separa da altre installazioni sullo stesso server.
     */
    private static function nomeMysql(string $nome): string
    {
        $completo = DB::connection()->getDatabaseName().':'.$nome;

        return strlen($completo) <= self::LUNGHEZZA_MASSIMA ? $completo : 'gestionale:'.sha1($completo);
    }

    /** true ottenuto, false occupato, null GET_LOCK non utilizzabile. */
    private static function getLock(string $nome): ?bool
    {
        try {
            $esito = DB::selectOne('SELECT GET_LOCK(?, 0) AS ottenuto', [$nome]);
        } catch (\Throwable $e) {
            Log::warning('LockNominato: GET_LOCK non disponibile, uso la cache', ['lock' => $nome, 'error' => $e->getMessage()]);

            return null;
        }

        $valore = $esito->ottenuto ?? null;

        return $valore === null ? null : (int) $valore === 1;
    }

    private static function releaseLock(string $nome): void
    {
        try {
            DB::selectOne('SELECT RELEASE_LOCK(?) AS rilasciato', [$nome]);
        } catch (\Throwable $e) {
            // La connessione è caduta: il server ha già rilasciato il lock
            Log::warning('LockNominato: RELEASE_LOCK fallito', ['lock' => $nome, 'error' => $e->getMessage()]);
        }
    }
}
