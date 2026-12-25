<?php

namespace App\Http\Controllers\FrontendPubblico\Account;

use App\Http\Controllers\Controller;
use App\Http\Requests\FrontendPubblico\PrenotaEventoRequest;
use App\Models\Account;
use App\Models\Associazione;
use App\Models\Evento;
use App\Models\Prenotazione;
use App\Models\Tutela;
use App\Services\Prenotazioni\PrenotazioneException;
use App\Services\Prenotazioni\PrenotazioneService;
use App\Support\OraItaliana;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class TutelaController extends Controller
{
    public function index(Request $request, Associazione $associazione): View
    {
        $account = $request->user('account');
        abort_unless($account instanceof Account && $account->associazione_id === $associazione->id, 404);

        return view('pubblico.account.tutele', [
            'associazione' => $associazione,
            'account' => $account,
            'tutele' => Tutela::attivePer($account)->with('socio')->get(),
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

        try {
            $prenotazione = $service->crea($account, $evento, 1, $rapporto, $request->tariffe());
        } catch (PrenotazioneException $e) {
            return back()->withErrors(['evento' => $e->getMessage()])->withInput();
        }

        return redirect()->route('pubblico.prenotazioni.esito', [$associazione->slug, $prenotazione->id]);
    }
}
