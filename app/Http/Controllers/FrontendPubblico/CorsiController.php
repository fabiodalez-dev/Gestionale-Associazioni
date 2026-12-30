<?php

namespace App\Http\Controllers\FrontendPubblico;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Associazione;
use App\Models\Corso;
use App\Services\Asd\IscrizioneCorsoOnline;
use App\Support\PaginaIncorporata;
use App\Support\RitornoSito;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Corsi sul mini-sito: elenco e scheda per tutti, iscrizione per i soci con
 * un account e per i loro minori tutelati.
 */
class CorsiController extends Controller
{
    public function __construct(private readonly IscrizioneCorsoOnline $online) {}

    public function index(Request $request, Associazione $associazione): View
    {
        $corsi = $this->online->catalogo($associazione, sito: true)->get();
        // In un altro sito solo il catalogo: le iscrizioni di chi ha fatto l'accesso restano qui
        $incorporata = PaginaIncorporata::origine($request) !== null;
        $account = $incorporata ? null : $request->user('account');
        $persone = $account instanceof Account ? $this->online->persone($account) : [];
        $mie = $this->online->delle(array_map(fn ($s) => $s->id, array_values($persone)));
        abort_if(! $incorporata && $corsi->isEmpty() && $mie->isEmpty(), 404);

        return view('pubblico.corsi.index', compact('associazione', 'corsi', 'mie'));
    }

    public function show(Request $request, Associazione $associazione, string $corso): View
    {
        $corso = $this->corso($associazione, $corso);
        $account = $request->user('account');

        return view('pubblico.corsi.show', [
            'associazione' => $associazione,
            'corso' => $corso,
            'sito' => RitornoSito::richiesto($associazione, $request->query('ritorno')),
            'account' => $account,
            'persone' => $account instanceof Account && $account->hasVerifiedEmail() ? $this->online->persone($account) : [],
        ] + $this->online->scheda($corso));
    }

    public function store(Request $request, Associazione $associazione, string $corso): RedirectResponse
    {
        $corso = $this->corso($associazione, $corso);
        /** @var Account $account */
        $account = $request->user('account');
        $persone = $this->online->persone($account);
        $per = (string) $request->input('per', 'me');
        abort_unless(isset($persone[$per]), 403);

        $iscrizione = $this->online->iscriviDa($request, $corso, $persone[$per]);
        $pagina = match (true) {
            $iscrizione->quota_id === null => route('pubblico.corsi.index', $associazione->slug),
            $per === 'me' => route('pubblico.account.tessera', $associazione->slug),
            default => route('pubblico.account.tutele.show', [$associazione->slug, $per]),
        };

        return redirect()->to($pagina)->with('success', $this->online->messaggio($iscrizione));
    }

    private function corso(Associazione $associazione, string $id): Corso
    {
        return $this->online->catalogo($associazione, sito: true)->findOrFail($id);
    }
}
