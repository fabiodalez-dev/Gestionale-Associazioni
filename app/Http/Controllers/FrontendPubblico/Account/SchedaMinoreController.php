<?php

namespace App\Http\Controllers\FrontendPubblico\Account;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Associazione;
use App\Models\SchedaMinore;
use App\Models\Socio;
use App\Models\Tutela;
use App\Services\Asd\SchedeMinori;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Scheda riservata del minore: la scrive e la firma il tutore. */
class SchedaMinoreController extends Controller
{
    public function __construct(private readonly SchedeMinori $schede) {}

    public function show(Request $request, Associazione $associazione): View
    {
        [$tutela, $socio, $account] = $this->minore($request, $associazione, ancheSpenta: true);
        $scheda = $this->schede->scheda($socio);
        if ($scheda !== null) {
            $this->schede->annotaAccesso($socio, $account);
        }

        return view('pubblico.account.scheda-minore', [
            'associazione' => $associazione,
            'tutela' => $tutela,
            'socio' => $socio,
            'scheda' => $scheda,
            'attiva' => $this->schede->attive($associazione),
            'daRinnovare' => $scheda !== null && $this->schede->daRinnovare($scheda),
        ]);
    }

    public function store(Request $request, Associazione $associazione): RedirectResponse
    {
        [$tutela, $socio, $account] = $this->minore($request, $associazione);
        $dati = $request->validate([
            'avvisi' => ['nullable', 'string', 'max:2000'],
            'note' => ['nullable', 'string', 'max:2000'],
            'contatti' => ['nullable', 'array', 'max:3'],
            'contatti.*.nome' => ['nullable', 'required_with:contatti.*.telefono', 'string', 'max:150'],
            'contatti.*.telefono' => ['nullable', 'required_with:contatti.*.nome', 'string', 'max:30'],
            'autorizzati' => ['nullable', 'array', 'max:5'],
            'autorizzati.*.nome' => ['nullable', 'required_with:autorizzati.*.documento', 'string', 'max:150'],
            'autorizzati.*.documento' => ['nullable', 'string', 'max:100'],
            'uscita_autonoma' => ['nullable', 'boolean'],
            'consenso' => ['accepted'],
        ], attributes: ['avvisi' => 'allergie e farmaci', 'contatti.*.nome' => 'nome', 'contatti.*.telefono' => 'telefono', 'autorizzati.*.nome' => 'nome', 'consenso' => 'consenso']);

        $scheda = $this->schede->salva($socio, $account, $dati);
        $this->schede->mandaCodice($scheda, $account);

        return $this->torna($associazione, $tutela, 'Scheda salvata. Per firmarla scrivi il codice che ti abbiamo mandato per email.');
    }

    public function codice(Request $request, Associazione $associazione): RedirectResponse
    {
        [$tutela, $socio, $account] = $this->minore($request, $associazione);
        $this->schede->mandaCodice($this->daFirmare($socio), $account);

        return $this->torna($associazione, $tutela, 'Ti abbiamo mandato un nuovo codice.');
    }

    public function firma(Request $request, Associazione $associazione): RedirectResponse
    {
        [$tutela, $socio, $account] = $this->minore($request, $associazione);
        $codice = $request->validate(['codice' => ['required', 'digits:6']])['codice'];
        $this->schede->firma($this->daFirmare($socio), $account, $codice, $request);

        return $this->torna($associazione, $tutela, 'Scheda firmata.');
    }

    public function destroy(Request $request, Associazione $associazione): RedirectResponse
    {
        [$tutela, $socio] = $this->minore($request, $associazione, ancheSpenta: true);
        $this->schede->elimina($socio);

        return $this->schede->attive($associazione) ? $this->torna($associazione, $tutela, 'Scheda cancellata.')
            : redirect()->route('pubblico.account.tutele.show', [$associazione->slug, $tutela])->with('success', __('Scheda cancellata.'));
    }

    /** @return array{Tutela, Socio, Account} */
    private function minore(Request $request, Associazione $associazione, bool $ancheSpenta = false): array
    {
        /** @var Tutela $tutela */
        $tutela = $request->attributes->get(Tutela::class);
        /** @var Account $account */
        $account = $request->user('account');

        $socio = $tutela->socio ?? abort(404);
        // Il consenso si ritira anche a funzione spenta
        abort_unless($ancheSpenta ? $this->schede->raggiungibile($socio) : $this->schede->attive($associazione), 404);

        return [$tutela, $socio, $account];
    }

    private function daFirmare(Socio $socio): SchedaMinore
    {
        $scheda = $this->schede->scheda($socio);
        abort_if($scheda === null || $scheda->firmata_il !== null, 404);

        return $scheda;
    }

    private function torna(Associazione $associazione, Tutela $tutela, string $messaggio): RedirectResponse
    {
        return redirect()->route('pubblico.account.tutele.scheda', [$associazione->slug, $tutela])->with('success', $messaggio);
    }
}
