<?php

namespace App\Http\Controllers\EventiVita;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\CalendarioFeedToken;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Accesso\ObbligoDoppioFattore;
use App\Services\EventiVita\CalendarioPersonaleService;
use App\Services\EventiVita\IcsService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/**
 * Calendario personale iCalendar (issue #38).
 *
 * - GET /calendario/{token}.ics: feed pubblico (fuori da auth, con
 *   throttle). Il token si risolve per hash; tenant e proprietario arrivano
 *   dal token. Token inesistente, revocato o di un proprietario non più
 *   valido: 404 uniforme.
 * - /calendario-personale (auth + tenant): pagina dello staff per generare,
 *   rigenerare o disattivare il proprio URL.
 */
class CalendarioPersonaleController extends Controller
{
    /** Ogni quanti minuti al massimo aggiornare last_used_at. */
    private const MINUTI_AGGIORNAMENTO_USO = 15;

    public function feed(string $token, CalendarioPersonaleService $calendario, IcsService $ics): Response
    {
        $feedToken = CalendarioFeedToken::risolvi($token);
        abort_if($feedToken === null, 404);

        $associazione = Associazione::query()->find($feedToken->associazione_id);
        abort_if($associazione === null || ! $associazione->attiva, 404);

        app()->instance('tenant.pubblico', $associazione->id);

        $proprietario = $this->proprietario($feedToken);
        abort_if($proprietario === null, 404);

        if ($proprietario instanceof Utente) {
            // Permessi (can) e perimetro di sede (scope "sede") del proprietario,
            // non di un'eventuale sessione aperta nello stesso browser
            Auth::guard('web')->setUser($proprietario);
            $voci = $calendario->vociStaff($proprietario, $associazione);
        } else {
            $voci = $calendario->vociSocio($proprietario, $associazione);
        }

        if ($feedToken->last_used_at === null || $feedToken->last_used_at->lt(now()->subMinutes(self::MINUTI_AGGIORNAMENTO_USO))) {
            CalendarioFeedToken::allTenants()->whereKey($feedToken->id)->update(['last_used_at' => now()]);
        }

        return response($ics->vcalendar($voci, $associazione->nome), 200, [
            'Content-Type' => 'text/calendar; charset=UTF-8',
            'Content-Disposition' => 'inline; filename="calendario.ics"',
            'Cache-Control' => 'private, max-age=900',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }

    /**
     * Pagina admin: stato dell'URL personale e azioni.
     */
    public function show(Request $request): View
    {
        /** @var Utente $utente */
        $utente = $request->user();
        $token = $request->session()->get('calendario_token');

        return view('eventi-vita.calendario-personale', [
            'calendarioToken' => CalendarioFeedToken::attivoDi($utente, $this->tenant()),
            'calendarioUrl' => is_string($token) ? route('calendario-personale.feed', ['token' => $token]) : null,
        ]);
    }

    public function genera(Request $request): RedirectResponse
    {
        /** @var Utente $utente */
        $utente = $request->user();

        $token = CalendarioFeedToken::genera($utente, $this->tenant());

        return redirect()
            ->route('calendario-personale.show')
            ->with('calendario_token', $token)
            ->with('success', 'Nuovo indirizzo del calendario creato: il precedente non funziona più.');
    }

    public function revoca(Request $request): RedirectResponse
    {
        /** @var Utente $utente */
        $utente = $request->user();

        CalendarioFeedToken::revoca($utente, $this->tenant());

        return redirect()
            ->route('calendario-personale.show')
            ->with('success', 'Indirizzo del calendario disattivato.');
    }

    /**
     * Tenant corrente dello staff (super admin: quello selezionato).
     */
    protected function tenant(): string
    {
        $id = CalendarioFeedToken::currentAssociazioneId();
        abort_if($id === null || $id === CalendarioFeedToken::NESSUN_TENANT, 404);

        return $id;
    }

    /**
     * Proprietario ancora valido nel tenant del token, altrimenti null.
     */
    protected function proprietario(CalendarioFeedToken $token): Utente|Socio|null
    {
        if ($token->proprietario_type === (new Utente)->getMorphClass()) {
            $utente = Utente::query()->find($token->proprietario_id);

            if (! $utente instanceof Utente || ! $utente->puoEntrare() || app(ObbligoDoppioFattore::class)->bloccato($utente)) {
                return null;
            }

            return $utente->isSuperAdmin() || $utente->associazione_id === $token->associazione_id ? $utente : null;
        }

        if ($token->proprietario_type === (new Socio)->getMorphClass()) {
            // Senza scope di contesto (sede/tenant di un'eventuale sessione):
            // vincoli espliciti su tenant del token e soci non eliminati
            $socio = Socio::query()->withoutGlobalScopes()
                ->where('associazione_id', $token->associazione_id)
                ->whereNull('deleted_at')
                ->whereKey($token->proprietario_id)
                ->first();

            // Stessa regola dell'area soci (EnsureSocioValido): chi ha cessato,
            // è tornato in attesa o ha perso l'accesso non legge più il feed
            return $socio instanceof Socio && $socio->puoAccedereAreaSoci() ? $socio : null;
        }

        return null;
    }
}
