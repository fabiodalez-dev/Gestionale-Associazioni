<?php

namespace App\Services\Accesso;

use App\Http\Requests\AreaSoci\LoginSocioRequest;
use App\Mail\AccountCollegatoSocioMail;
use App\Models\Associazione;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Email\TenantNotificationMailer;
use App\Settings\AccessoSettings;
use Illuminate\Auth\Events\Failed;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;

/**
 * Accesso dei soci con il provider OpenID Connect dell'installazione (#500).
 * È un modo in più per entrare, come le passkey: chi non ha una password non
 * entra, e il collegamento lo crea solo il socio dal suo profilo. Conta il
 * «sub», mai l'email.
 *
 * Il giro con il provider è quello di AccessoOidc; qui ci sono le regole
 * dell'area soci. I gruppi dello staff non valgono per i soci.
 */
class OidcSoci
{
    public function __construct(private readonly AccessoOidc $oidc) {}

    public function nome(): string
    {
        return $this->oidc->nome();
    }

    /** Se la pagina di accesso, unica per tutte le associazioni, mostra il pulsante. */
    public function daQualcheParte(): bool
    {
        return $this->oidc->attivo() && AccessoSettings::daQualcheParte('oidc');
    }

    public function attivo(?Associazione $associazione): bool
    {
        return $this->oidc->attivo() && ($associazione?->impostazioni(AccessoSettings::class)->oidc ?? false);
    }

    /** Falso anche se il collegamento è con un provider che non è più quello configurato. */
    public function collegato(Socio $socio): bool
    {
        return $this->oidc->vale($socio);
    }

    /** L'indirizzo del provider. Con $socio si collega il suo account, senza si entra. */
    public function avvia(Request $request, ?Socio $socio = null): string
    {
        return $socio === null
            ? $this->oidc->avvia($request, AccessoEsterno::SOCIO_ENTRA)
            : $this->oidc->avvia($request, AccessoEsterno::SOCIO_COLLEGA, $socio, $this->impronta($socio));
    }

    /**
     * Collega l'account con cui la persona è appena tornata dal provider. Se nel
     * frattempo sono cambiate la password o l'email, chi aveva cominciato può
     * non essere più chi ha diritto alla scheda.
     *
     * @param  array{sub: string, email: string, utente: ?string, invito: ?string}  $identita
     */
    public function collega(?Socio $socio, array $identita): void
    {
        if ($socio === null || $socio->id !== $identita['utente'] || ! $socio->puoAccedereAreaSoci()
            || ! hash_equals($this->impronta($socio), (string) $identita['invito']) || ! $this->attivo($socio->associazione)) {
            throw new AccessoEsternoNegato('La richiesta di collegamento con '.$this->nome().' è scaduta: riprova.');
        }
        try {
            $this->scrivi($socio, $this->oidc->chiavi($identita['sub']) + ['oidc_email' => $identita['email'] !== '' ? $identita['email'] : null]);
        } catch (UniqueConstraintViolationException) {
            throw new AccessoEsternoNegato('Questo account '.$this->nome().' è già collegato a un\'altra scheda della tua associazione.');
        }

        // L'avviso non deve far fallire il collegamento, già salvato
        rescue(fn () => TenantNotificationMailer::avvisa($socio, new AccountCollegatoSocioMail($socio, trim($this->nome().' '.$identita['email']))));
        activity('sicurezza')->causedByAnonymous()->performedOn($socio)->log('Il socio ha collegato un account '.$this->nome().' per entrare nell\'area soci');
    }

    /** @param  Utente|null  $chi  l'operatore; null se è il socio */
    public function scollega(Socio $socio, ?Utente $chi = null): void
    {
        $this->scrivi($socio, Socio::SENZA_OIDC);

        activity('sicurezza')->causedByAnonymous()->causedBy($chi)->performedOn($socio)
            ->log(($chi === null ? 'Il socio ha scollegato' : 'Scollegato').' l\'account '.$this->nome().' per entrare nell\'area soci');
    }

    /**
     * Le schede in cui può entrare chi è tornato dal provider: una persona può
     * essere socia di più associazioni della stessa installazione.
     *
     * @param  array{sub: string, email: string}  $identita
     * @return Collection<int, Socio>
     */
    public function schede(array $identita): Collection
    {
        $chiavi = $this->oidc->chiavi($identita['sub']);
        $trovate = Socio::allTenants()->with('associazione')->where($chiavi)->orderBy('id')->limit(LoginSocioRequest::MAX_CANDIDATI)->get()
            // Il database può non distinguere le maiuscole e gli spazi in fondo
            ->filter(fn (Socio $s): bool => array_all($chiavi, fn (string $valore, string $colonna): bool => hash_equals((string) $s->getAttribute($colonna), $valore)))
            ->values();
        $valide = $trovate->filter(fn (Socio $s): bool => $s->puoAccedereAreaSoci() && $this->attivo($s->associazione))->values();
        if ($valide->isEmpty()) {
            event(new Failed('socio', $trovate->count() === 1 ? $trovate->first() : null, ['email' => $identita['email']]));

            throw new AccessoEsternoNegato('Con questo account '.$this->nome().' non si apre nessuna area soci: entra con email e password e collegalo dal tuo profilo.');
        }

        return $valide;
    }

    /** Se la scheda scelta è ancora aperta a questo account: nel frattempo può essere stata scollegata. */
    public function apre(Socio $socio, string $sub): bool
    {
        return $this->attivo($socio->associazione) && $this->collegato($socio) && hash_equals((string) $socio->oidc_sub, $sub);
    }

    private function impronta(Socio $socio): string
    {
        return hash_hmac('sha256', $socio->password_hash.'|'.$socio->email, (string) config('app.key'));
    }

    /**
     * Senza eventi: non è una modifica dell'anagrafica, quindi niente webhook.
     *
     * @param  array<string, ?string>  $colonne
     */
    private function scrivi(Socio $socio, array $colonne): void
    {
        $socio->forceFill($colonne)->saveQuietly();
    }
}
