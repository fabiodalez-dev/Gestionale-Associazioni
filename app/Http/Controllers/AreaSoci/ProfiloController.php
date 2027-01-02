<?php

namespace App\Http\Controllers\AreaSoci;

use App\Http\Controllers\Controller;
use App\Http\Requests\AreaSoci\AggiornaProfiloRequest;
use App\Models\CalendarioFeedToken;
use App\Models\IscrizionePush;
use App\Models\Socio;
use App\Services\Accesso\OidcSoci;
use App\Services\Accesso\PasskeySoci;
use App\Services\FrontendPubblico\LinguaSito;
use App\Services\Registro\RecessoOnline;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ProfiloController extends Controller
{
    public function show(Request $request, RecessoOnline $recesso, PasskeySoci $passkey, OidcSoci $oidc): View
    {
        /** @var Socio $socio */
        $socio = $request->user('socio');

        $token = $request->session()->get('calendario_token');

        return view('area-soci.profilo', [
            'dispositiviPush' => IscrizionePush::query()->where('socio_id', $request->user('socio')?->getAuthIdentifier())->count(),
            'socio' => $socio,
            'lingue' => $socio->associazione === null ? [] : LinguaSito::offerte($socio->associazione),
            'urlRecesso' => $recesso->visibile($socio) ? route('area-soci.recesso') : null,
            'passkey' => $socio->passkeys()->orderBy('created_at')->get(),
            'passkeyAttive' => PasskeySoci::attive($socio->associazione),
            'passkeyConfermato' => $passkey->confermato($request, $socio),
            'oidc' => $oidc,
            'valoriCampi' => $socio->valoriCampiPersonalizzati()->with('campo')->get(),
            'tags' => $socio->tags()->get(),
            'calendarioToken' => CalendarioFeedToken::attivoDi($socio, $socio->associazione_id),
            'calendarioUrl' => is_string($token) ? route('calendario-personale.feed', ['token' => $token]) : null,
        ]);
    }

    /**
     * Il socio aggiorna SOLO i propri recapiti (telefono, indirizzo, citta, cap)
     * e la preferenza email_opt_out. Gli altri campi sono read-only server-side.
     */
    public function update(AggiornaProfiloRequest $request): RedirectResponse
    {
        /** @var Socio $socio */
        $socio = $request->user('socio');

        $dati = $request->safe()->only(['telefono', 'indirizzo', 'citta', 'cap']);
        $dati['email_opt_out'] = $request->boolean('email_opt_out');
        $dati += array_filter(['lingua' => $request->validated('lingua')]);

        $socio->fill($dati)->save();

        return redirect()
            ->route('area-soci.profilo')
            ->with('success', 'Profilo aggiornato con successo.');
    }

    /**
     * Genera (o rigenera) l'indirizzo del calendario personale (issue #38):
     * il token in chiaro passa in sessione per la sola pagina successiva.
     */
    public function generaCalendario(Request $request): RedirectResponse
    {
        /** @var Socio $socio */
        $socio = $request->user('socio');

        $token = CalendarioFeedToken::genera($socio, $socio->associazione_id);

        return redirect()
            ->route('area-soci.profilo')
            ->with('calendario_token', $token)
            ->with('success', 'Nuovo indirizzo del calendario creato: il precedente non funziona più.');
    }

    public function revocaCalendario(Request $request): RedirectResponse
    {
        /** @var Socio $socio */
        $socio = $request->user('socio');

        CalendarioFeedToken::revoca($socio, $socio->associazione_id);

        return redirect()
            ->route('area-soci.profilo')
            ->with('success', 'Indirizzo del calendario disattivato.');
    }
}
