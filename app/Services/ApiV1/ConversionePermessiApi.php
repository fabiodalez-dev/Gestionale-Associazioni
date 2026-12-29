<?php

namespace App\Services\ApiV1;

use App\Models\Utente;
use Illuminate\Support\Facades\DB;

/**
 * Porta chiavi e token creati fino alla 0.19 ai permessi per risorsa (#335),
 * senza togliere né aggiungere accessi: ciò che oggi non apre niente
 * (tessere:write) sparisce, perché domani potrebbe aprire qualcosa. La tabella
 * è fissa e non segue PermessiApi, che crescerà.
 */
final class ConversionePermessiApi
{
    private const NUOVI = [
        'soci:read' => ['soci:read'],
        'soci:write' => ['soci:write'],
        'soci:*' => ['soci:read', 'soci:write'],
        'tessere:read' => ['tessere:read'],
        'tessere:*' => ['tessere:read'],
        'quote:read' => ['quote:read'],
        'quote:*' => ['quote:read'],
        'eventi:read' => ['eventi:read', 'eventi.partecipanti:read'],
        'eventi:write' => ['eventi.checkin:write'],
        'eventi:*' => ['eventi:read', 'eventi.partecipanti:read', 'eventi.checkin:write'],
        // I nomi nuovi restano: un aggiornamento interrotto a metà si può rilanciare
        'eventi.partecipanti:read' => ['eventi.partecipanti:read'],
        'eventi.checkin:write' => ['eventi.checkin:write'],
    ];

    /** @return int chiavi e token cambiati */
    public function esegui(): int
    {
        return $this->tabella('api_keys', 'permessi', fn (object $riga): bool => $riga->associazione_id === null && (bool) $riga->globale)
            + $this->tabella('personal_access_tokens', 'abilities', fn (object $riga): bool => DB::table('utenti')
                ->where('id', $riga->tokenable_id)->where('ruolo', Utente::RUOLO_SUPER_ADMIN)->whereNull('associazione_id')->exists());
    }

    /**
     * @param  array<int, mixed>  $vecchi
     * @return list<string>
     */
    public static function converti(array $vecchi, bool $globale): array
    {
        if (in_array('*', $vecchi, true)) {
            return ['*'];
        }
        $nuovi = [];
        foreach ($vecchi as $permesso) {
            array_push($nuovi, ...(is_string($permesso) ? self::NUOVI[$permesso] ?? [] : []));
        }
        // Prima bastava una credenziale valida, con qualsiasi permesso
        $nuovi[] = 'azioni-esterne:write';
        if ($globale) {
            $nuovi[] = 'associazioni:read';
        }

        return array_values(array_unique($nuovi));
    }

    /** @param  callable(object): bool  $globale */
    private function tabella(string $tabella, string $colonna, callable $globale): int
    {
        $cambiati = 0;
        foreach (DB::table($tabella)->orderBy('id')->get() as $riga) {
            $vecchi = json_decode((string) $riga->{$colonna}, true);
            $vecchi = is_array($vecchi) ? array_values($vecchi) : [];
            $nuovi = self::converti($vecchi, $globale($riga));
            if ($nuovi !== $vecchi) {
                $cambiati += DB::table($tabella)->where('id', $riga->id)->update([$colonna => json_encode($nuovi)]);
            }
        }

        return $cambiati;
    }
}
