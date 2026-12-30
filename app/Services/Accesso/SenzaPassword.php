<?php

namespace App\Services\Accesso;

use App\Models\Utente;
use Illuminate\Http\Request;

/**
 * Chi entra solo con Google o con l'SSO e una password non ce l'ha, o con «Solo
 * SSO» non la può usare (#306). Le
 * azioni che la chiedono si confermano in un altro modo: un nuovo accesso al
 * provider OpenID Connect o il codice dell'app di verifica. Google non sa
 * chiedere di nuovo l'accesso: vale solo per attivare la prima volta la
 * verifica in due passaggi.
 */
class SenzaPassword
{
    /** Chiave nella sessione: chi ha appena rifatto l'accesso al provider, e quando. */
    public const SESSIONE = 'accesso_riconfermato';

    private const MINUTI = 10;

    public function __construct(private readonly AccessiEsterni $accessi) {}

    public function riguarda(Utente $utente): bool
    {
        return SoloSso::attivo() || (bool) $utente->senza_password;
    }

    /** Se può confermare con il codice dell'app di verifica. */
    public function conCodice(Utente $utente): bool
    {
        return $this->riguarda($utente) && $utente->hasEnabledTwoFactorAuthentication();
    }

    /**
     * Super admin senza verifica in due passaggi, dove non è obbligatoria: può
     * confermare con la sola password, o rifacendo l'accesso. Chi l'ha attiva
     * scrive sempre il codice, e chi entra solo con Google deve attivarla,
     * perché non resterebbe nessuna prova.
     */
    public function bastaSenzaCodice(Utente $utente): bool
    {
        return $utente->isSuperAdmin()
            && ! config('sicurezza.super_admin_2fa_obbligatoria', true)
            && ! $utente->hasEnabledTwoFactorAuthentication()
            && (! $this->riguarda($utente) || array_any($this->servizi($utente), fn (AccessoEsterno $a): bool => $a->chiedeDiNuovoLAccesso()));
    }

    /**
     * I servizi con cui può confermare la propria identità.
     *
     * @return list<AccessoEsterno>
     */
    public function servizi(Utente $utente): array
    {
        if (! $this->riguarda($utente)) {
            return [];
        }
        $utilizzabili = $this->utilizzabili($utente);
        $sicuri = array_values(array_filter($utilizzabili, fn (AccessoEsterno $a): bool => $a->chiedeDiNuovoLAccesso()));

        // Chi non sa chiedere di nuovo l'accesso vale solo se non c'è altro
        return $sicuri !== [] || $utente->hasEnabledTwoFactorAuthentication() ? $sicuri : $utilizzabili;
    }

    /** Il super admin può farlo anche con una password: è la prova che serve prima di accendere «Solo SSO». */
    public function confermaCon(Utente $utente, AccessoEsterno $servizio): bool
    {
        if ($utente->isSuperAdmin() && $servizio->chiedeDiNuovoLAccesso() && $servizio->attivo() && $servizio->vale($utente)) {
            return true;
        }

        return array_any($this->servizi($utente), fn (AccessoEsterno $a): bool => $a->sigla() === $servizio->sigla());
    }

    /**
     * Il servizio a cui rifare l'accesso prima di un'azione delicata, oltre al
     * codice; null se basta il codice o l'accesso è appena stato rifatto.
     */
    public function daRiconfermare(Request $request, Utente $utente): ?AccessoEsterno
    {
        return $this->accessoRifatto($request, $utente)
            ? null
            : collect($this->servizi($utente))->first(fn (AccessoEsterno $a): bool => $a->chiedeDiNuovoLAccesso());
    }

    /**
     * Perché adesso non può collegare o scollegare un account; null se può.
     * Chi trova una sessione aperta non deve poterci aggiungere il proprio
     * account: serve un accesso rifatto o, con Google, il codice.
     */
    public function primaDiCollegare(Request $request, Utente $utente): ?string
    {
        if (! $this->riguarda($utente) || $this->accessoRifatto($request, $utente)) {
            return null;
        }
        $servizio = $this->daRiconfermare($request, $utente);

        return match (true) {
            $servizio !== null => 'Prima di collegare o scollegare un account conferma la tua identità con '.$servizio->nome().'.',
            ! $utente->hasEnabledTwoFactorAuthentication() => 'Prima di collegare o scollegare un account attiva la verifica in due passaggi.',
            default => null,
        };
    }

    public function accessoRifatto(Request $request, Utente $utente): bool
    {
        $fatta = $request->session()->get(self::SESSIONE);

        return is_array($fatta) && $fatta['utente'] === $utente->id && $fatta['quando'] > now()->subMinutes(self::MINUTI)->getTimestamp();
    }

    /** L'identità è confermata: vale anche per il middleware `password.confirm`. */
    public function confermata(Request $request, Utente $utente, bool $conAccesso): void
    {
        $request->session()->put('auth.password_confirmed_at', now()->getTimestamp());
        if ($conAccesso) {
            $request->session()->put(self::SESSIONE, ['utente' => $utente->id, 'quando' => now()->getTimestamp()]);
        }
    }

    /**
     * Se il profilo può mostrare i codici di recupero. Per chi non ha una
     * password valgono come conferma: una sessione trovata aperta non deve
     * bastare per leggerli.
     */
    public function vedeCodiciDiRecupero(Request $request, Utente $utente): bool
    {
        return ! $this->riguarda($utente)
            || now()->getTimestamp() - (int) $request->session()->get('auth.password_confirmed_at', 0) <= (int) config('auth.password_timeout', 10800);
    }

    /** Senza password e senza un altro servizio attivo, scollegando questo non entrerebbe più. */
    public function resterebbeFuori(Utente $utente, AccessoEsterno $scollegato): bool
    {
        return $this->riguarda($utente)
            && array_filter($this->utilizzabili($utente), fn (AccessoEsterno $a): bool => $a->sigla() !== $scollegato->sigla()) === [];
    }

    /** @return list<AccessoEsterno> servizi attivi con cui questa persona può entrare */
    private function utilizzabili(Utente $utente): array
    {
        return array_values(array_filter($this->accessi->attivi(), fn (AccessoEsterno $a): bool => $a->vale($utente)));
    }
}
