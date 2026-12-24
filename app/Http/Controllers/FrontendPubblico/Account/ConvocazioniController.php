<?php

namespace App\Http\Controllers\FrontendPubblico\Account;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Associazione;
use App\Models\Convocato;
use App\Models\Tutela;
use App\Services\Asd\Convocazioni;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Convocazioni del minore: risponde il tutore. */
class ConvocazioniController extends Controller
{
    public function __construct(private readonly Convocazioni $convocazioni) {}

    public function index(Request $request, Associazione $associazione): View
    {
        abort_unless($associazione->asd()->attiva, 404);
        $tutela = $this->tutela($request);
        $socio = $tutela->socio ?? abort(404);

        return view('pubblico.account.tutela-convocazioni', [
            'associazione' => $associazione,
            'tutela' => $tutela,
            'socio' => $socio,
            'convocati' => $this->convocazioni->delSocio($socio),
            'servizio' => $this->convocazioni,
        ]);
    }

    public function rispondi(Request $request, Associazione $associazione, string $tutela, string $convocato): RedirectResponse
    {
        abort_unless($associazione->asd()->attiva, 404);
        $rapporto = $this->tutela($request);
        $riga = $this->convocazioni->delSocio($rapporto->socio ?? abort(404))->firstWhere('id', $convocato);
        abort_unless($riga instanceof Convocato, 404);
        /** @var Account $account */
        $account = $request->user('account');
        $this->convocazioni->rispondi($request, $riga, $account->nome_completo);

        return redirect()->route('pubblico.account.tutele.convocazioni', [$associazione->slug, $rapporto])->with('success', __('Risposta mandata.'));
    }

    private function tutela(Request $request): Tutela
    {
        /** @var Tutela $tutela */
        $tutela = $request->attributes->get(Tutela::class);

        return $tutela;
    }
}
