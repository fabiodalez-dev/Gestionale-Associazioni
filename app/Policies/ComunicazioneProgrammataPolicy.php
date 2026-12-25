<?php

namespace App\Policies;

use App\Models\ComunicazioneProgrammata;
use App\Models\EmailQueue;
use App\Models\NewsletterInviata;
use App\Models\Utente;
use App\Support\PerimetroSedi;
use Illuminate\Support\Facades\Gate;

/** Per vedere e gestire un invio programmato servono gli stessi permessi dell'invio immediato. */
class ComunicazioneProgrammataPolicy
{
    public function viewAny(Utente $utente): bool
    {
        return self::tipiVisibili($utente) !== [];
    }

    public function update(Utente $utente, ComunicazioneProgrammata $programmata): bool
    {
        // Chi vede solo alcune sedi gestisce solo i suoi invii: gli altri possono andare a tutti
        return (PerimetroSedi::sediDi($utente) === null || $programmata->creata_da === $utente->id)
            && Gate::forUser($utente)->allows('send', $programmata->isNewsletter() ? NewsletterInviata::class : EmailQueue::class);
    }

    /** @return list<string> */
    public static function tipiVisibili(Utente $utente): array
    {
        $gate = Gate::forUser($utente);

        return array_keys(array_filter([
            ComunicazioneProgrammata::TIPO_COMUNICAZIONE => $gate->allows('viewAny', EmailQueue::class),
            ComunicazioneProgrammata::TIPO_NEWSLETTER => $gate->allows('viewAny', NewsletterInviata::class),
        ]));
    }
}
