<?php

namespace App\Http\Controllers\FrontendPubblico;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Associazione;
use App\Models\ModuloOnline;
use App\Models\Socio;
use App\Services\Moduli\RaccoltaRisposte;
use App\Support\LegameSessione;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Compilazione di un modulo online dal sito. */
class ModuloPubblicoController extends Controller
{
    public function show(Request $request, Associazione $associazione, string $modulo): View
    {
        // L'id come testo: chi è entrato nel gestionale di un'altra associazione vede comunque la pagina
        $modulo = $this->modulo($request, $associazione, $modulo);
        $socio = $this->socio($request, $associazione);

        return view('pubblico.modulo', [
            'associazione' => $associazione,
            'modulo' => $modulo,
            'socio' => $socio,
            'soloSoci' => $modulo->accesso === ModuloOnline::SOCI && $socio === null,
            'chiuso' => $modulo->chiusoPerche($socio),
        ]);
    }

    public function store(Request $request, Associazione $associazione, string $modulo, RaccoltaRisposte $risposte): RedirectResponse
    {
        $modulo = $this->modulo($request, $associazione, $modulo);
        $socio = $this->socio($request, $associazione);
        abort_if($modulo->accesso === ModuloOnline::SOCI && $socio === null, 403);
        $risposte->invia($modulo, $socio, $request);

        return redirect()->route('pubblico.moduli.show', array_filter([$associazione->slug, $modulo->id, 'invito' => $request->query('invito')]))
            ->with('success', __('Risposta inviata. Grazie!'));
    }

    private function modulo(Request $request, Associazione $associazione, string $id): ModuloOnline
    {
        $modulo = ModuloOnline::query()->withoutGlobalScopes()->where('associazione_id', $associazione->id)->where('pubblicato', true)->findOrFail($id);
        // Senza il codice del link non si dice nemmeno che il modulo esiste
        abort_if($modulo->accesso === ModuloOnline::INVITO && ! hash_equals($modulo->invito, $request->string('invito')->toString()), 404);

        return $modulo;
    }

    /** Il socio di chi è entrato, con l'account del sito o in area soci: mai dall'email scritta nel modulo. */
    private function socio(Request $request, Associazione $associazione): ?Socio
    {
        // Dopo un cambio di password una vecchia sessione non vale più, come nelle aree riservate
        $utente = fn (string $guard): mixed => LegameSessione::valida($request, $guard) ? $request->user($guard) : null;
        $account = $utente('account');
        $socio = $account instanceof Account && $account->attivo && $account->hasVerifiedEmail() ? $account->socio : null;
        $socio ??= $utente('socio');

        return $socio instanceof Socio && $socio->associazione_id === $associazione->id && $socio->isAttivo() ? $socio : null;
    }
}
