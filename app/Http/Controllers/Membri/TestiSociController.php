<?php

namespace App\Http\Controllers\Membri;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\PresaVisione;
use App\Models\Socio;
use App\Models\VersioneTesto;
use App\Services\Privacy\PreseVisione;
use App\Support\SocioInPagina;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Lettura e presa visione dei testi dell'associazione: dalle pagine dei soci
 * o dal link ricevuto per email. L'associazione arriva solo dalle rotte del sito.
 */
class TestiSociController extends Controller
{
    public function __construct(private readonly PreseVisione $prese) {}

    public function show(Request $request, ?Associazione $associazione = null): View
    {
        $pagina = SocioInPagina::da($request);
        $versione = $this->versione($request, $pagina->socio);

        return view('membri.testo', $pagina->vista() + [
            'versione' => $versione,
            'presa' => $this->presa($versione, $pagina->socio),
            'puoConfermare' => $pagina->puoConfermare(),
        ]);
    }

    public function conferma(Request $request, ?Associazione $associazione = null): RedirectResponse
    {
        $pagina = SocioInPagina::da($request);
        $versione = $this->versione($request, $pagina->socio);
        abort_unless($pagina->puoConfermare() && $versione->chiedi_presa_visione, 403);
        $this->prese->conferma($versione, $pagina->socio, ['modo' => $pagina->porta(), 'confermata_da' => $pagina->nome(), 'account_id' => $pagina->account?->id]);

        return redirect($pagina->rotta('documenti'))->with('success', __('Grazie: abbiamo registrato che hai letto il testo.'));
    }

    /** Nuova risposta a un consenso facoltativo che ha cambiato testo. */
    public function consenso(Request $request, ?Associazione $associazione = null): RedirectResponse
    {
        $pagina = SocioInPagina::da($request);
        abort_unless($pagina->puoConfermare(), 403);
        $dati = $request->validate(['chiave' => ['required', 'string', 'max:100'], 'risposta' => ['required', 'boolean']]);
        $fatto = $this->prese->rispondiConsenso($pagina->socio, $dati['chiave'], (bool) $dati['risposta'], $pagina->porta(), $request->ip());

        return redirect($pagina->rotta('documenti'))->with($fatto ? 'success' : 'warning', $fatto ? __('Risposta registrata.') : __('A questo consenso avevi già risposto.'));
    }

    public function link(Request $request): View
    {
        [$versione, $socio] = $this->daLink($request);

        return view('membri.testo-da-link', [
            'versione' => $versione, 'socio' => $socio, 'associazione' => $socio->associazione,
            'presa' => $this->presa($versione, $socio), 'indirizzo' => $request->fullUrl(),
        ]);
    }

    public function confermaLink(Request $request): RedirectResponse
    {
        [$versione, $socio, $nome] = $this->daLink($request);
        abort_unless($versione->chiedi_presa_visione, 403);
        $this->prese->conferma($versione, $socio, ['modo' => 'link', 'confermata_da' => $socio->isMinorenne() ? $nome.' (per '.$socio->nome_completo.')' : $nome]);

        return redirect($request->fullUrl());
    }

    /** @return array{0: VersioneTesto, 1: Socio, 2: string} */
    private function daLink(Request $request): array
    {
        $socio = Socio::allTenants()->withoutGlobalScope('sede')->findOrFail((string) $request->route('socio'));
        $recapito = $this->prese->recapito($socio);
        abort_unless($socio->partecipaAllaVitaSociale() && $recapito !== null
            && hash_equals(PreseVisione::impronta($recapito['email']), (string) $request->query('a')), 404);

        return [$this->versione($request, $socio), $socio, $recapito['nome']];
    }

    private function versione(Request $request, Socio $socio): VersioneTesto
    {
        return VersioneTesto::allTenants()->where('associazione_id', $socio->associazione_id)->leggibili()->findOrFail((string) $request->route('versione'));
    }

    private function presa(VersioneTesto $versione, Socio $socio): ?PresaVisione
    {
        return PresaVisione::query()->withoutGlobalScopes()->where('versione_id', $versione->id)->where('socio_id', $socio->id)->first();
    }
}
