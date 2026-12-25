<?php

namespace App\Http\Controllers\Attestati;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Associazione;
use App\Models\AttestatoPartecipazione;
use App\Models\Socio;
use App\Models\Tutela;
use App\Services\Attestati\AttestatiPartecipazione;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gli attestati visti da chi li riceve: area soci, area account (anche per
 * il minore tutelato) e link dell'email. Quelli di altri, o annullati, sono 404.
 */
class AttestatiSocioController extends Controller
{
    public function __construct(private readonly AttestatiPartecipazione $attestati) {}

    public function index(Request $request): View
    {
        return view('area-soci.attestati', ['attestati' => $this->attestati->delSocio($this->socio($request))->get()]);
    }

    public function areaSoci(Request $request, string $attestato): Response
    {
        return $this->pdf($this->socio($request), $attestato);
    }

    public function account(Request $request, Associazione $associazione, string $attestato): Response
    {
        /** @var Account $account */
        $account = $request->user('account');

        return $this->pdf($account->socio()->withoutGlobalScope('associazione')->where('associazione_id', $associazione->id)->firstOrFail(), $attestato);
    }

    public function tutela(Request $request, Associazione $associazione, string $tutela, string $attestato): Response
    {
        $rapporto = $request->attributes->get(Tutela::class);
        abort_unless($rapporto instanceof Tutela && $rapporto->socio !== null, 404);

        return $this->pdf($rapporto->socio, $attestato);
    }

    /** Dal link firmato dell'email: vale finché l'attestato è valido. */
    public function link(string $attestato): Response
    {
        $riga = AttestatoPartecipazione::query()->withoutGlobalScopes()->findOrFail($attestato);

        return $this->pdf(Socio::query()->withoutGlobalScopes(['associazione', 'sede'])->findOrFail($riga->socio_id), $attestato);
    }

    private function pdf(Socio $socio, string $attestato): Response
    {
        $query = $this->attestati->delSocio($socio)->whereKey($attestato);
        abort_unless($query->exists(), 404);

        return $this->attestati->scarica(Associazione::query()->findOrFail($socio->associazione_id), $query, 'attestato');
    }

    private function socio(Request $request): Socio
    {
        /** @var Socio $socio */
        $socio = $request->user('socio');

        return $socio;
    }
}
