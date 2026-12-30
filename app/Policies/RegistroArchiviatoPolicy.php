<?php

namespace App\Policies;

use App\Models\RegistrazioneProtocollo;
use App\Models\RegistroArchiviato;
use App\Models\Utente;
use App\Models\VolontarioRegistro;

/**
 * Le copie archiviate seguono le regole del loro registro: il protocollo quelle
 * del protocollo; libro soci e volontari quelle di chi vede tutti i soci di
 * tutte le sedi, perché la copia li contiene tutti.
 */
class RegistroArchiviatoPolicy
{
    public function before(Utente $utente): ?bool
    {
        return $utente->isSuperAdmin() ? true : null;
    }

    public function elenca(Utente $utente, string $tipo): bool
    {
        return $utente->can('viewAny', self::registro($tipo));
    }

    public function archivia(Utente $utente, string $tipo): bool
    {
        return $this->elenca($utente, $tipo) && $utente->can('create', self::registro($tipo));
    }

    public function view(Utente $utente, RegistroArchiviato $registro): bool
    {
        return $registro->associazione_id === $utente->associazione_id && $this->elenca($utente, (string) $registro->tipo);
    }

    public function delete(Utente $utente, RegistroArchiviato $registro): bool
    {
        return $this->view($utente, $registro) && $utente->can($registro->tipo === RegistroArchiviato::PROTOCOLLO ? 'verbali.delete' : 'soci.delete');
    }

    /** @return class-string */
    private static function registro(string $tipo): string
    {
        return $tipo === RegistroArchiviato::PROTOCOLLO ? RegistrazioneProtocollo::class : VolontarioRegistro::class;
    }
}
