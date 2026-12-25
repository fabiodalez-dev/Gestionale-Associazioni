<?php

namespace App\Services\Email;

/** Lettura dei record DNS, separata dal controllo del dominio per poterla sostituire. */
class LettoreDns
{
    /** Molti hosting condivisi spengono la funzione (disable_functions). */
    public function disponibile(): bool
    {
        return function_exists('dns_get_record');
    }

    /** @return list<string>|null i record TXT; null se il DNS non ha risposto e quindi non si sa */
    public function txt(string $nome): ?array
    {
        // Un secondo per domanda invece di dieci. Vale se il processo non ha ancora
        // usato il DNS: il tetto complessivo lo mette ControlloDominioPosta
        if (function_exists('putenv')) {
            putenv('RES_OPTIONS=timeout:1 attempts:1');
        }

        // Il punto finale evita un secondo giro con il dominio locale del server
        $record = @dns_get_record($nome.'.', DNS_TXT);

        return $record === false ? null : array_map(fn (array $r): string => (string) ($r['txt'] ?? ''), $record);
    }
}
