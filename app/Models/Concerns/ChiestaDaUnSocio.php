<?php

namespace App\Models\Concerns;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\Socio;
use App\Models\Tutela;
use App\Models\Utente;
use App\Support\PerimetroSedi;
use Illuminate\Support\Collection;

/**
 * Cosa chiesta da un socio nelle sue pagine (App\Support\SocioInPagina), con
 * socio_id, account_id e da_tutore: chi se ne occupa e dove arriva la risposta.
 */
trait ChiestaDaUnSocio
{
    /**
     * Chi può occuparsene: attivo, con il permesso e con la sede di quel socio.
     *
     * @return Collection<int, Utente>
     */
    public function incaricabili(string $permesso): Collection
    {
        $sede = Socio::query()->withoutGlobalScopes()->whereKey($this->socio_id)->value('sede_id');

        return Utente::query()->withoutGlobalScopes()->where('associazione_id', $this->associazione_id)->where('attivo', true)
            ->orderBy('cognome')->orderBy('nome')->get()
            ->filter(function (Utente $u) use ($permesso, $sede): bool {
                $sedi = PerimetroSedi::sediDi($u);

                return $u->can($permesso) && ($sedi === null || in_array($sede, $sedi, true));
            })->values()->toBase();
    }

    /**
     * Chi ha scritto come tutore riceve la risposta solo finché ha la tutela;
     * il socio sul suo account, se è ancora il suo, o all'indirizzo della scheda.
     */
    public function indirizzoRisposta(): ?string
    {
        $account = Account::query()->withoutGlobalScope('associazione')->find($this->account_id);
        if ($account !== null && (! $account->isAttivo() || ! $account->hasVerifiedEmail())) {
            $account = null;
        }
        if ($this->da_tutore) {
            return $account !== null && Tutela::attivePer($account)->where('socio_id', $this->socio_id)->exists() ? $account->email : null;
        }
        if ($account !== null && $account->socio_id === $this->socio_id) {
            return $account->email;
        }
        $socio = Socio::query()->withoutGlobalScopes()->whereNull('deleted_at')->find($this->socio_id);

        return $socio !== null && filled($socio->email) && ! $socio->emailNonFunziona() ? $socio->email : null;
    }

    /** La pagina dei soci con questo nome, dalla stessa porta da cui è stata chiesta. */
    public function paginaDelSocio(string $rotta): string
    {
        $slug = Associazione::query()->whereKey($this->associazione_id)->value('slug');
        $tutela = $this->da_tutore ? Tutela::allTenants()->where('account_id', $this->account_id)->where('socio_id', $this->socio_id)->whereNull('revocata_at')->latest('valida_dal')->first() : null;

        return match (true) {
            $tutela !== null => route('pubblico.account.tutele.'.$rotta, [$slug, $tutela]),
            $this->account_id !== null && filled($slug) => route('pubblico.account.'.$rotta, $slug),
            default => route('area-soci.'.$rotta),
        };
    }
}
