<?php

namespace App\Services\Plugin;

use App\Models\Utente;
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
}
