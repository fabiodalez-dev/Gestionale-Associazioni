<?php

namespace App\Services\Plugin;

use App\Models\Utente;
use App\Support\RuoliAssociazione;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Permessi dei plugin, «plugin.<nome>.<azione>». Il prefisso è riservato:
 * RolesSeeder riporta i ruoli alla matrice del programma ma questi li lascia.
 */
class PermessiPlugin
{
    public const PREFISSO = 'plugin.';

    /** Crea quelli nuovi con i ruoli proposti dal plugin; quelli che ci sono già non si toccano. */
    public function crea(Manifesto $plugin): void
    {
        foreach ($plugin->permessi as $azione => $permesso) {
            $nome = $plugin->permesso($azione);
            if (Permission::query()->where(['name' => $nome, 'guard_name' => 'web'])->exists()) {
                continue;
            }
            Permission::findOrCreate($nome, 'web');
            foreach ([Utente::RUOLO_SUPER_ADMIN, Utente::RUOLO_ADMIN_ASSOCIAZIONE, ...$permesso['ruoli']] as $ruolo) {
                Role::findOrCreate($ruolo, 'web')->givePermissionTo($nome);
            }
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * I ruoli dello staff che hanno ogni permesso; vuoto se il plugin non è mai stato acceso.
     *
     * @return array<string, list<string>> azione => ruoli
     */
    public function ruoli(Manifesto $plugin): array
    {
        $ruoli = [];
        foreach (array_keys($plugin->permessi) as $azione) {
            $permesso = Permission::query()->where(['name' => $plugin->permesso($azione), 'guard_name' => 'web'])->first();
            if ($permesso !== null) {
                $ruoli[$azione] = array_values(array_intersect(array_keys(RuoliAssociazione::RUOLI_STAFF), $permesso->roles()->pluck('name')->all()));
            }
        }

        return $ruoli;
    }

    /**
     * Per la tabella dei permessi delle cariche: solo i plugin in funzione adesso in quell'associazione.
     *
     * @return array<string, list<string>> etichetta => ruoli
     */
    public function matrice(string $associazioneId): array
    {
        $righe = [];
        foreach (app(CaricaPlugin::class)->caricati() as $plugin) {
            if (! app(AmbitiPlugin::class)->valeIn($plugin->nome, $associazioneId)) {
                continue;
            }
            foreach ($this->ruoli($plugin) as $azione => $ruoli) {
                $righe[$plugin->titolo.': '.$plugin->permessi[$azione]['titolo']] = [Utente::RUOLO_ADMIN_ASSOCIAZIONE, ...$ruoli];
            }
        }

        return $righe;
    }

    /** @param  array<string, list<string>>  $scelti  azione => ruoli dello staff; gli amministratori restano */
    public function assegna(Manifesto $plugin, array $scelti): void
    {
        foreach (array_keys($this->ruoli($plugin)) as $azione) {
            Permission::findByName($plugin->permesso($azione), 'web')
                ->syncRoles([Utente::RUOLO_SUPER_ADMIN, Utente::RUOLO_ADMIN_ASSOCIAZIONE, ...($scelti[$azione] ?? [])]);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
