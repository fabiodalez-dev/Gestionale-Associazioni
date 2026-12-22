<?php

namespace App\Services\Pagamenti;

use App\Models\Account;
use App\Models\Socio;

/**
 * Chi ha pagato online dal proprio account, nella forma usata dalla
 * ricevuta (nome e codice fiscale). Il codice fiscale è quello del socio
 * collegato all'account o, se il nome coincide, quello del tutore nella
 * scheda del minore; altrimenti manca e lo inserisce la segreteria.
 */
final class PaganteOnline
{
    /** @return array{nome: string, codice_fiscale: string|null}|null null se paga il socio stesso */
    public static function per(Account $account, ?Socio $socio): ?array
    {
        $nome = trim($account->nome_completo);
        if ($nome === '' || ($socio !== null && $account->socio_id === $socio->id)) {
            return null;
        }

        $cf = $account->socio_id !== null
            ? Socio::allTenants()->withTrashed()->whereKey($account->socio_id)->value('codice_fiscale')
            : null;
        if (blank($cf) && $socio !== null && self::parole($socio->tutore_nome) === self::parole($nome)) {
            $cf = $socio->tutore_codice_fiscale;
        }

        return ['nome' => mb_substr($nome, 0, 200), 'codice_fiscale' => filled($cf) ? (string) $cf : null];
    }

    /**
     * "Rossi Mario" e "Mario Rossi" sono la stessa persona.
     *
     * @return list<string>
     */
    private static function parole(?string $nome): array
    {
        $parole = preg_split('/\s+/u', mb_strtolower(trim((string) $nome)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        sort($parole);

        return $parole;
    }
}
