<?php

namespace App\Support;

use App\Models\Associazione;
use App\Models\Socio;

/**
 * Modalità ASD/SSD (#116): i moduli sportivi sono accesi solo se la forma
 * dell'ente è ASD o SSD (EnteSettings). Il dato vive su
 * Associazione::isSportiva(); qui si risolve anche per id o per il tenant
 * corrente, con il risultato tenuto per la durata della richiesta.
 *
 * Usato dal middleware 'modalita.sportiva' (rotte dei moduli sportivi) e
 * dalla direttiva Blade @sportiva ... @endsportiva (menu e riquadri).
 */
final class ModalitaSportiva
{
    private const CHIAVE = 'modalita_sportiva';

    /**
     * Modalità sportiva dell'associazione indicata (modello o id), oppure
     * del tenant corrente. Senza tenant, o con un'associazione che non
     * esiste, è spenta.
     */
    public static function attiva(Associazione|string|null $associazione = null): bool
    {
        if ($associazione instanceof Associazione) {
            return $associazione->isSportiva();
        }

        $id = $associazione ?? self::tenantCorrente();
        if ($id === null || $id === '') {
            return false;
        }

        $memoria = app('request')->attributes;
        $chiave = self::CHIAVE.'.'.$id;
        if (! $memoria->has($chiave)) {
            $memoria->set($chiave, Associazione::query()->find($id)?->isSportiva() ?? false);
        }

        return (bool) $memoria->get($chiave);
    }

    /** Id del tenant corrente (utente, socio, account, mini-sito o sessione). */
    public static function tenantCorrente(): ?string
    {
        return Socio::currentAssociazioneId();
    }

    /** Scorda i valori letti: chiamato quando la forma dell'ente cambia. */
    public static function dimentica(): void
    {
        $memoria = app('request')->attributes;
        foreach (array_keys($memoria->all()) as $chiave) {
            if (str_starts_with((string) $chiave, self::CHIAVE.'.')) {
                $memoria->remove($chiave);
            }
        }
    }
}
