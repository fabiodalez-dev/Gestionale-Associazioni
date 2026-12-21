<?php

namespace Tests\Concerns;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Support\Facades\DB;

/**
 * SQLite ignora lockForUpdate e sharedLock: con questa grammatica il lock
 * finisce nel testo della query come commento (accettato da SQLite), e un
 * test può controllare dal registro delle query che una lettura sia sotto
 * lock.
 */
trait LockVisibili
{
    protected function mostraLock(): void
    {
        $connessione = DB::connection();
        $connessione->setQueryGrammar(new class($connessione) extends SQLiteGrammar
        {
            protected function compileLock(Builder $query, $value)
            {
                if (is_string($value)) {
                    return '';
                }

                return $value ? ' /* for update */' : ' /* lock in share mode */';
            }
        });
    }

    /**
     * Query eseguite da $azione, nell'ordine.
     *
     * @return list<string>
     */
    protected function queryDi(callable $azione): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $azione();
        } finally {
            DB::disableQueryLog();
        }

        return array_values(array_map(fn (array $q): string => (string) $q['query'], DB::getQueryLog()));
    }
}
