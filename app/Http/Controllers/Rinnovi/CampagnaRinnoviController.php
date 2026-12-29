<?php

namespace App\Http\Controllers\Rinnovi;

use App\Http\Controllers\Controller;
use App\Http\Requests\Rinnovi\InviaCampagnaRinnoviRequest;
use App\Models\Associazione;
use App\Models\Tessera;
use App\Services\Asd\ProlungaTessereStagione;
use App\Services\RegistroAttivita\Annota;
use App\Services\Rinnovi\CampagnaRinnoviService;
use App\Services\Rinnovi\TessereInScadenza;
use App\Services\Tessere\AnnoSociale;
use App\Services\Tessere\TessereEmessePrima;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Campagna rinnovi (f.2) dell'anno in corso o, a fine anno, del successivo
 * (#336): pagina admin con i soci attivi senza tessera dell'anno, stato per socio (inviata/pagata/rinnovata),
 * contatori e invio massivo delle email con link di pagamento personale.
 *
 * Permessi: area tessere (TesseraPolicy — la campagna emette tessere
 * tramite il pagamento delle quote).
 */
class CampagnaRinnoviController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private readonly CampagnaRinnoviService $campagna) {}

    public function index(Request $request, ProlungaTessereStagione $prolunga): View|RedirectResponse
    {
        $this->authorize('viewAny', Tessera::class);

        $associazione = $this->associazioneCorrente();

        if ($associazione === null) {
            return redirect()->route('dashboard')->with('warning', 'Seleziona prima un\'associazione.');
        }

        // Anno sociale in corso: stagione sportiva per le ASD a stagione (issue #83)
        $annoSociale = AnnoSociale::per($associazione);
        $anno = $this->campagna->annoScelto($associazione, $request->query('anno'));
        $soci = $this->campagna->sociDaRinnovare($associazione, $anno);

        return view('rinnovi.campagna', [
            'associazione' => $associazione,
            'anno' => $anno,
            'annoSociale' => $annoSociale,
            'etichettaAnno' => $annoSociale->etichetta($anno),
            'anni' => $this->campagna->anni($associazione),
            // Senza nessuno da rinnovare si spiega perché la campanella conta ancora tessere
            'inScadenza' => $soci->isEmpty() ? TessereInScadenza::soci($associazione) : 0,
            'giorniScadenza' => TessereInScadenza::giorni($associazione),
            'daProlungare' => $soci->isEmpty() ? $prolunga->daProlungare($associazione)['totale'] ?? 0 : 0,
            'emessePrima' => $soci->isEmpty() && $annoSociale->sociale() ? TessereEmessePrima::query($associazione, $annoSociale, $anno)->count() : 0,
            'soci' => $soci,
            'contatori' => $this->campagna->contatori($associazione, $anno, $soci),
        ]);
    }

    public function invia(InviaCampagnaRinnoviRequest $request): RedirectResponse
    {
        $associazione = $this->associazioneCorrente();

        if ($associazione === null) {
            return redirect()->route('dashboard')->with('warning', 'Seleziona prima un\'associazione.');
        }

        // Senza anno vale quello in corso, come prima della scelta
        $anno = (int) ($request->validated('anno') ?? AnnoSociale::per($associazione)->inCorso());
        if (! in_array($anno, $this->campagna->anni($associazione), true)) {
            throw ValidationException::withMessages(['anno' => 'Per quest\'anno la campagna non è disponibile: riapri la pagina e scegli di nuovo.']);
        }

        /** @var list<string> $socioIds */
        $socioIds = $request->validated('socio_ids');

        $esito = $this->campagna->inviaMassivo($associazione, $anno, $socioIds);

        Annota::invio(Tessera::class, 'Campagna rinnovi '.AnnoSociale::per($associazione)->etichetta($anno), $esito['accodate']);

        $messaggio = 'Campagna rinnovi '.AnnoSociale::per($associazione)->etichetta($anno).": {$esito['accodate']} email accodate.";
        if ($esito['saltati'] > 0) {
            $messaggio .= " {$esito['saltati']} soci saltati (senza email, opt-out o già rinnovati).";
        }

        return redirect()->route('campagna-rinnovi.index', $request->validated('anno') === null ? [] : ['anno' => $anno])->with('success', $messaggio);
    }

    private function associazioneCorrente(): ?Associazione
    {
        $id = session('associazione_id');

        return $id ? Associazione::query()->find($id) : null;
    }
}
