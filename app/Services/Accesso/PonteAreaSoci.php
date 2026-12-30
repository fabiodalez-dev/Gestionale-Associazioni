<?php

namespace App\Services\Accesso;

use App\Mail\SchedaCollegataMail;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Email\TenantNotificationMailer;
use App\Support\LegameSessione;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\SessionGuard;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;

/**
 * Dal pannello all'area soci senza un secondo accesso (#411), per chi è
 * operatore e anche socio. Il collegamento lo crea solo la persona, con tutti e
 * due gli accessi aperti: con la sola email, o scelto da un amministratore,
 * qualcuno potrebbe votare al posto di un altro. Un amministratore può solo toglierlo.
 */
class PonteAreaSoci
{
    /** Chiave nella sessione: «id utente|id socio» di un'area soci aperta dal pannello. */
    public const SESSIONE = 'ponte_area_soci';

    /** La scheda collegata, se si può ancora aprire. È la propria: le sedi assegnate nel pannello non contano. */
    public function socio(Utente $utente): ?Socio
    {
        if ($utente->socio_id === null || $utente->associazione_id === null) {
            return null;
        }
        $socio = Socio::allTenants()->withoutGlobalScope('sede')->where('associazione_id', $utente->associazione_id)->find($utente->socio_id);

        return $socio !== null && $socio->puoAccedereAreaSoci() && hash_equals((string) $utente->socio_impronta, $this->impronta($socio)) ? $socio : null;
    }

    /**
     * La scheda che può collegare adesso: quella con cui è entrato nell'area soci,
     * in questo browser. Un'area soci aperta dal pannello non vale: rifarebbe da
     * sola un collegamento appena tolto.
     */
    public function daCollegare(Request $request, Utente $utente): ?Socio
    {
        $socio = $request->session()->has(self::SESSIONE) ? null : auth('socio')->user();

        return $socio instanceof Socio && $utente->associazione_id !== null && $socio->associazione_id === $utente->associazione_id
            && $socio->id !== $this->socio($utente)?->id && $socio->puoAccedereAreaSoci() && LegameSessione::valida($request, 'socio') ? $socio : null;
    }

    /** False se la scheda è già collegata a un altro operatore. */
    public function collega(Utente $utente, Socio $socio): bool
    {
        try {
            $utente->forceFill(['socio_id' => $socio->id, 'socio_impronta' => $this->impronta($socio)])->save();
        } catch (UniqueConstraintViolationException) {
            $utente->refresh();

            return false;
        }
        activity('sicurezza')->causedBy($utente)->performedOn($utente)->log('Collegata la propria scheda socio per passare all\'area soci');
        // Basta un'area soci lasciata aperta su un computer condiviso: chi è il socio lo viene a sapere
        rescue(fn () => TenantNotificationMailer::avvisa($socio, new SchedaCollegataMail($socio, $utente->nome_completo)));

        return true;
    }

    public function scollega(Utente $utente, Utente $chi): void
    {
        $utente->forceFill(Utente::SENZA_SOCIO)->save();
        activity('sicurezza')->causedBy($chi)->performedOn($utente)->log('Scollegata la scheda socio per passare all\'area soci');
    }

    public function entra(Request $request, Utente $utente, Socio $socio): void
    {
        // Chi è già dentro con la sua password resta com'è: quell'accesso non dipende dal pannello
        if (auth('socio')->id() === $socio->id && LegameSessione::valida($request, 'socio')) {
            return;
        }
        auth('socio')->login($socio);
        // Dopo il login, che toglie il segno di un passaggio precedente
        $request->session()->put(self::SESSIONE, $utente->id.'|'.$socio->id);
        activity('accessi')->causedBy($utente)->performedOn($utente)->event('area_soci')->log('Passaggio dal pannello alla propria area soci');
    }

    /**
     * A ogni richiesta, in qualunque pagina: un'area soci aperta dal pannello
     * vale finché valgono l'accesso al pannello e il collegamento.
     *
     * @throws AuthenticationException se la pagina è dell'area soci appena chiusa
     */
    public function controlla(Request $request): void
    {
        if (! $request->hasSession() || ! $request->session()->has(self::SESSIONE)) {
            return;
        }
        $utente = auth('web')->user();
        $socio = auth('socio')->user();
        if (! $utente instanceof Utente || ! $socio instanceof Socio || $request->session()->get(self::SESSIONE) !== $utente->id.'|'.$socio->id
            || $this->socio($utente)?->id !== $socio->id) {
            $this->chiudi($request);
            // Laravel riconosce il socio prima di arrivare qui: la pagina proseguirebbe senza nessuno
            if (auth()->getDefaultDriver() === 'socio') {
                throw new AuthenticationException('Unauthenticated.', ['socio'], $request->expectsJson() ? null : route('area-soci.login'));
            }
        }
    }

    /** Il pannello si chiude contro la volontà di chi lo usa: con lui l'area soci che ne è nata. */
    public function chiudi(Request $request): void
    {
        if ($request->session()->has(self::SESSIONE)) {
            $sessione = auth('socio');
            if ($sessione->check()) {
                LegameSessione::chiudi($request, 'socio');
            } elseif ($sessione instanceof SessionGuard) {
                // Già uscito da sé, o scheda che ora non si trova (nel cestino, di un'altra associazione):
                // niente uscita nel registro, dove sarebbe senza nome, ma se la scheda torna non deve riaprirsi
                $request->session()->forget($sessione->getName());
            }
            $request->session()->forget(self::SESSIONE);
        }
    }

    private function impronta(Socio $socio): string
    {
        return hash('sha256', $socio->getAuthPassword().'|'.$socio->email);
    }
}
