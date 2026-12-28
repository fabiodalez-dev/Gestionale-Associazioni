<?php

namespace App\Http\Controllers\FrontendPubblico\Account;

use App\Http\Controllers\Concerns\ChiedeDatiPartecipanti;
use App\Http\Controllers\Controller;
use App\Http\Requests\FrontendPubblico\PrenotaEventoRequest;
use App\Models\Account;
use App\Models\Associazione;
use App\Models\Evento;
use App\Models\Prenotazione;
use App\Models\Tutela;
use App\Services\Prenotazioni\DatiPartecipanti;
use App\Services\Prenotazioni\PrenotazioneException;
use App\Services\Prenotazioni\PrenotazioneService;
use App\Support\OraItaliana;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class TutelaController extends Controller
{
    use ChiedeDatiPartecipanti;

    public function index(Request $request, Associazione $associazione): View
    {
        $account = $request->user('account');
        abort_unless($account instanceof Account && $account->associazione_id === $associazione->id, 404);

        return view('pubblico.account.tutele', [
            'associazione' => $associazione,
            'account' => $account,
            'tutele' => Tutela::attivePer($account)->get(),
        ]);
    }

    public function prenotazioni(Request $request, Associazione $associazione): View
    {
        /** @var Tutela $tutela */
        $tutela = $request->attributes->get(Tutela::class);
        $socio = $tutela->socio;
        abort_if($socio === null, 404);

        return view('pubblico.account.tutela-prenotazioni', [
            'associazione' => $associazione,
            'tutela' => $tutela,
            'socio' => $socio,
            'prenotazioni' => Prenotazione::query()->delSocio($socio)->with('evento')->latest()->paginate(15),
            'eventi' => Evento::forAssociazione($associazione->id)->pubblicati()
                ->where('data_evento', '>', OraItaliana::adesso())->where('iscrizioni_aperte', true)
                ->with(['tariffe' => fn ($q) => $q->attive()->orderByDesc('prezzo')])->orderBy('data_evento')->get()->filter(fn (Evento $evento) => $evento->isPrenotabile()),
        ]);
    }

    public function prenota(PrenotaEventoRequest $request, Associazione $associazione, string $tutela, string $evento, PrenotazioneService $service): RedirectResponse
    {
        /** @var Account $account */
        $account = $request->user('account');
        /** @var Tutela $rapporto */
        $rapporto = $request->attributes->get(Tutela::class);
        $evento = Evento::forAssociazione($associazione->id)->pubblicati()->findOrFail($evento);

        if ($evento->chiedeDati() && ! $request->boolean('dati')) {
            return redirect()->route('pubblico.account.tutele.partecipanti', [$associazione->slug, $tutela, $evento->id] + $this->sceltaPosti($request));
        }
        $dati = $evento->chiedeDati() ? app(DatiPartecipanti::class)->valida($request, $evento) : null;

        try {
            $prenotazione = $service->crea($account, $evento, 1, $rapporto, $request->tariffe(), $dati);
        } catch (PrenotazioneException $e) {
            return back()->withErrors(['evento' => $e->getMessage()])->withInput();
        }

        return redirect()->route('pubblico.prenotazioni.esito', [$associazione->slug, $prenotazione->id]);
    }

    /** Dati del minore e condizioni da accettare, prima di prenotare il suo posto. */
    public function partecipanti(PrenotaEventoRequest $request, Associazione $associazione, string $tutela, string $evento): View|RedirectResponse
    {
        /** @var Account $account */
        $account = $request->user('account');
        /** @var Tutela $rapporto */
        $rapporto = $request->attributes->get(Tutela::class);
        abort_if($rapporto->socio === null, 404);
        $evento = Evento::forAssociazione($associazione->id)->pubblicati()->findOrFail($evento);

        $elenco = route('pubblico.account.tutele.prenotazioni', [$associazione->slug, $tutela]);
        if (! $evento->chiedeDati()) {
            return redirect($elenco);
        }
        try {
            return $this->paginaDati($request, $associazione, $evento, $account, $rapporto->socio, route('pubblico.account.tutele.prenota', [$associazione->slug, $tutela, $evento->id]), $elenco);
        } catch (PrenotazioneException $e) {
            return redirect($elenco)->withErrors(['evento' => $e->getMessage()]);
        }
    }
}
