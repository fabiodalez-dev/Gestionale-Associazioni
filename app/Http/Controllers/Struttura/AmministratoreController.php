<?php

namespace App\Http\Controllers\Struttura;

use App\Http\Controllers\Concerns\ConfermaIdentita;
use App\Http\Controllers\Controller;
use App\Http\Requests\Struttura\StoreAmministratoreRequest;
use App\Http\Requests\Struttura\UpdateAmministratoreRequest;
use App\Models\Associazione;
use App\Models\Utente;
use App\Services\Accesso\CambioCariche;
use App\Services\Accesso\InvitoStaff;
use App\Services\Accesso\SenzaPassword;
use App\Services\Accesso\SoloSso;
use App\Support\RuoliAssociazione;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Spatie\Permission\Models\Role;

/**
 * Utenti amministratori — SOLO super_admin
 * (corregge la falla legacy: la pagina era raggiungibile da chiunque loggato).
 */
class AmministratoreController extends Controller
{
    use ConfermaIdentita;

    public function __construct(private readonly CambioCariche $cambio, private readonly InvitoStaff $invito, private readonly SenzaPassword $senzaPassword, private readonly SoloSso $soloSso) {}

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Utente::class);

        $utenti = Utente::query()
            ->with('associazione')
            ->orderByDesc('ruolo') // super_admin prima (come nel legacy)
            ->orderBy('nome')
            ->get();

        $editUtente = $request->filled('edit')
            ? Utente::find($request->query('edit'))
            : null;

        // Solo associazioni attive nel select (spec §3.3)
        $associazioni = Associazione::query()
            ->where('attiva', true)
            ->orderBy('nome')
            ->get(['id', 'nome']);

        return view('struttura.amministratori.index', [
            'utenti' => $utenti,
            'editUtente' => $editUtente,
            'associazioni' => $associazioni,
            'ruoli' => Utente::RUOLI,
        ]);
    }

    public function store(StoreAmministratoreRequest $request): RedirectResponse
    {
        $dati = $request->validated();
        $this->confermaSeSuperAdmin($request, $dati['ruolo']);

        // Super admin non sono mai legati a un'associazione (spec §3.3)
        $associazioneId = $dati['ruolo'] === Utente::RUOLO_SUPER_ADMIN
            ? null
            : $dati['associazione_id'];

        $inviaInvito = SoloSso::attivo() || $request->boolean('invia_invito');

        $utente = Utente::create([
            'associazione_id' => $associazioneId,
            'nome' => $dati['nome'],
            'cognome' => $dati['cognome'] ?? '',
            'email' => $dati['email'],
            // Con invito: password casuale temporanea, verrà impostata dall'invitato
            'password_hash' => $dati['password'] ?? Str::password(24),
            'ruolo' => $dati['ruolo'],
            'attivo' => true,
        ]);

        $utente->assignRole(Role::findOrCreate($dati['ruolo'], 'web'));
        $this->cambio->fatto($utente, [], $request->user());

        $messaggio = 'Amministratore creato con successo.';

        if ($inviaInvito) {
            $messaggio .= $this->invito->invia($utente)
                ? ' Invito inviato via email.'
                : ' ATTENZIONE: invio dell\'invito non riuscito.';
        }

        return redirect()->route('amministratori.index')->with('success', $messaggio);
    }

    public function update(UpdateAmministratoreRequest $request, Utente $utente): RedirectResponse
    {
        $dati = $request->validated();
        $this->confermaSeSuperAdmin($request, $dati['ruolo'], $utente);
        [$associazionePrima, $ruoliPrima] = [$utente->associazione_id, $this->cambio->ruoli($utente)];
        $prima = $associazionePrima === ($dati['associazione_id'] ?? null) ? $ruoliPrima : [];

        // Un operatore che resta operatore nella stessa associazione conserva le sue cariche
        $cariche = $utente->ruolo === Utente::RUOLO_OPERATORE
            && $dati['ruolo'] === Utente::RUOLO_OPERATORE
            && $utente->associazione_id === ($dati['associazione_id'] ?? null)
                ? $utente->getRoleNames()->intersect(array_keys(RuoliAssociazione::RUOLI_STAFF))->values()->all()
                : [];

        $utente->fill([
            'nome' => $dati['nome'],
            'cognome' => $dati['cognome'] ?? '',
            'email' => $dati['email'],
            'ruolo' => $dati['ruolo'],
            'associazione_id' => $dati['ruolo'] === Utente::RUOLO_SUPER_ADMIN
                ? null
                : $dati['associazione_id'],
        ]);

        $disattivato = false;
        if ($request->has('attivo')) {
            $disattivato = $utente->attivo && ! $request->boolean('attivo');
            $utente->attivo = $request->boolean('attivo');
        }

        // Password opzionale: vuota = invariata (spec §3.4)
        $passwordImposta = ! empty($dati['password']);
        if ($passwordImposta) {
            $utente->password_hash = $dati['password']; // hashed dal cast
        }

        if ($disattivato || $passwordImposta) {
            // Un invito pendente non deve poter riaprire l'account né
            // sovrascrivere la password appena imposta
            $utente->forceFill(Utente::invitoChiuso());
        }

        // Nuova email o riattivazione: il collegamento con l'SSO non c'è più. Con
        // una password appena imposta però si entra già
        $daInvitare = ! $passwordImposta && $utente->attivo && $utente->isDirty(['email', 'attivo']) && $this->senzaPassword->riguarda($utente);
        $utente->save();
        $utente->syncRoles($cariche !== [] ? $cariche : [Role::findOrCreate($dati['ruolo'], 'web')]);
        $this->cambio->fatto($utente, $prima, $request->user());
        if ($associazionePrima !== null && $associazionePrima !== $utente->associazione_id) {
            // Anche l'associazione che lascia deve sapere che non ha più le sue cariche
            $this->cambio->registra($utente, $ruoliPrima, $request->user(), associazioneId: $associazionePrima);
        }

        if ($disattivato || $passwordImposta) {
            // La revoca vale subito: sessioni aperte e remember-me non
            // sopravvivono alla disattivazione o a una password imposta
            $utente->revocaSessioni();
        }

        $messaggio = 'Amministratore aggiornato con successo.';
        if ($daInvitare && ! $this->soloSso->puoEntrare($utente)) {
            $messaggio .= $this->invito->invia($utente)
                ? ' Non ha più un account collegato per entrare: gli è arrivato un nuovo invito via email.'
                : ' ATTENZIONE: non ha più un account collegato per entrare e l\'invito non è partito.';
        }

        return redirect()->route('amministratori.index')->with('success', $messaggio);
    }

    /**
     * Un super admin in più, o con un'altra password, aprirebbe tutto ciò che
     * chiede la conferma dell'identità: vale la stessa regola (#386).
     */
    private function confermaSeSuperAdmin(Request $request, string $ruolo, ?Utente $utente = null): void
    {
        if ($ruolo === Utente::RUOLO_SUPER_ADMIN || $utente?->isSuperAdmin() === true) {
            /** @var Utente $chi */
            $chi = $request->user();
            $this->confermaPrivilegi($request, $chi, 'conferma_password');
        }
    }

    public function destroy(Request $request, Utente $utente): RedirectResponse
    {
        if ($request->user()->cannot('delete', $utente)) {
            $motivo = $utente->id === $request->user()->id
                ? 'Non puoi eliminare il tuo stesso account.'
                : ($utente->isSuperAdmin()
                    ? 'Impossibile eliminare l\'ultimo super admin.'
                    : 'Operazione non consentita.');

            return redirect()->route('amministratori.index')->with('error', $motivo);
        }

        $utente->delete();

        return redirect()->route('amministratori.index')->with('success', 'Amministratore eliminato.');
    }

    /**
     * Reinvio dell'invito a impostare la password.
     */
    public function reinviaInvito(Request $request, Utente $utente): RedirectResponse
    {
        Gate::authorize('update', $utente);

        // Un invito accettato non riattiva l'utente: inviarlo a un disattivato
        // produrrebbe solo un link che risponde 403
        if (! $utente->attivo) {
            return redirect()
                ->route('amministratori.index')
                ->with('error', 'L\'utente è disattivato: riattivalo prima di reinviare l\'invito.');
        }

        $inviato = $this->invito->invia($utente);

        return redirect()
            ->route('amministratori.index')
            ->with(
                $inviato ? 'success' : 'error',
                $inviato ? 'Invito reinviato.' : 'Invio dell\'invito non riuscito.'
            );
    }
}
