<?php

namespace App\Services\Accesso;

use App\Models\Associazione;
use App\Models\Utente;
use App\Notifications\Auth\DoppioFattoreRichiestoNotification;
use App\Settings\SicurezzaStaffSettings;
use Carbon\CarbonInterface;
use Throwable;

/**
 * Doppio fattore obbligatorio per lo staff, scelto dall'associazione per
 * ruolo o carica. I giorni di tolleranza si contano per persona, da quando
 * l'obbligo la riguarda (utenti.obbligo_2fa_dal): dopo resta raggiungibile
 * solo ciò che serve ad attivarlo (EnsureStaff2fa).
 *
 * Il super admin ha già il suo obbligo (EnsureSuperAdmin2fa).
 */
class ObbligoDoppioFattore
{
    public const GIORNI = 14;

    public function riguarda(Utente $utente): bool
    {
        if ($utente->isSuperAdmin() || ! $utente->attivo) {
            return false;
        }

        $ruoli = $utente->associazione?->impostazioni(SicurezzaStaffSettings::class)->doppio_fattore_ruoli ?? [];

        return $ruoli !== []
            && (($utente->isAdminAssociazione() && in_array(Utente::RUOLO_ADMIN_ASSOCIAZIONE, $ruoli, true)) || $utente->hasAnyRole($ruoli));
    }

    /** Ultimo momento utile per attivarlo; null se non è richiesto o è già attivo. */
    public function scadenza(Utente $utente): ?CarbonInterface
    {
        if ($utente->hasEnabledTwoFactorAuthentication()) {
            return null;
        }

        $this->allinea($utente);

        // Il giorno scritto negli avvisi è compreso
        return $utente->obbligo_2fa_dal?->copy()->timezone('Europe/Rome')->addDays(self::GIORNI)->endOfDay();
    }

    public function bloccato(Utente $utente): bool
    {
        return $this->scadenza($utente)?->isPast() ?? false;
    }

    /** Fa partire il conto, o lo azzera se l'obbligo non riguarda più la persona. */
    public function allinea(Utente $utente): void
    {
        $riguarda = $this->riguarda($utente);
        if ($riguarda === ($utente->obbligo_2fa_dal !== null)) {
            return;
        }

        $riga = Utente::query()->whereKey($utente->id)->toBase();
        if (! $riguarda) {
            $riga->update(['obbligo_2fa_dal' => null]);
            $utente->setAttribute('obbligo_2fa_dal', null)->syncOriginalAttribute('obbligo_2fa_dal');

            return;
        }

        // Due richieste insieme: il conto parte una volta e l'email è una
        $adesso = now()->startOfSecond();
        $partito = $riga->whereNull('obbligo_2fa_dal')->update(['obbligo_2fa_dal' => $adesso]) === 1;
        $utente->setAttribute('obbligo_2fa_dal', $partito ? $adesso : Utente::query()->whereKey($utente->id)->value('obbligo_2fa_dal'))
            ->syncOriginalAttribute('obbligo_2fa_dal');

        if ($partito && ! $utente->hasEnabledTwoFactorAuthentication()) {
            try {
                $utente->notify(new DoppioFattoreRichiestoNotification((string) $this->scadenza($utente)?->format('d/m/Y')));
            } catch (Throwable $e) {
                // L'avviso con la data è comunque in ogni pagina
                report($e);
            }
        }
    }

    public function allineaTutti(Associazione $associazione): void
    {
        Utente::query()->where('associazione_id', $associazione->id)->with('roles')->get()
            ->each(fn (Utente $utente) => $this->allinea($utente->setRelation('associazione', $associazione)));
    }
}
