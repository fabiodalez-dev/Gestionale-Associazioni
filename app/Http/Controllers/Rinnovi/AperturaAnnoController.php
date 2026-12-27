<?php

namespace App\Http\Controllers\Rinnovi;

use App\Http\Controllers\Concerns\AvvisaGiornoChiuso;
use App\Http\Controllers\Controller;
use App\Http\Requests\Rinnovi\GeneraAperturaAnnoRequest;
use App\Models\Associazione;
use App\Models\Quota;
use App\Services\Quote\TermineQuota;
use App\Services\Rinnovi\AperturaAnnoService;
use App\Services\Tessere\AnnoSociale;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

/**
 * Apertura anno sociale (f.5): pagina admin "Apri anno {anno}" con
 * anteprima (soci attivi, quote da generare, importi per tipo socio)
 * e generazione bulk idempotente delle quote del nuovo anno.
 *
 * Permessi: area quote (QuotaPolicy).
 */
class AperturaAnnoController extends Controller
{
    use AuthorizesRequests;
    use AvvisaGiornoChiuso;

    public function __construct(private readonly AperturaAnnoService $apertura) {}

    public function index(Request $request, TermineQuota $termine): View|RedirectResponse
    {
        $this->authorize('viewAny', Quota::class);

        $associazione = $this->associazioneCorrente();

        if ($associazione === null) {
            return redirect()->route('dashboard')->with('warning', 'Seleziona prima un\'associazione.');
        }

        // Anno sociale: stagione sportiva per le ASD a stagione (issue #83)
        $annoSociale = AnnoSociale::per($associazione);
        $annoCorrente = $annoSociale->corrente();
        $anno = $this->annoRichiesto($request->input('anno'), $annoCorrente + 1);

        return view('rinnovi.apertura-anno', [
            'associazione' => $associazione,
            'anno' => $anno,
            'annoProssimo' => $annoCorrente + 1,
            'annoCorrente' => $annoCorrente,
            'annoSociale' => $annoSociale,
            'anteprima' => $this->apertura->anteprima($associazione, $anno),
            'scadenzaPrevista' => $termine->regolaRinnovo($associazione, $anno),
        ]);
    }

    public function genera(GeneraAperturaAnnoRequest $request): RedirectResponse
    {
        $associazione = $this->associazioneCorrente();

        if ($associazione === null) {
            return redirect()->route('dashboard')->with('warning', 'Seleziona prima un\'associazione.');
        }

        $anno = (int) $request->validated('anno');

        $scadenza = $request->validated('scadenza');
        $create = $this->apertura->apri($associazione, $anno, $scadenza);
        $avvisa = fn (RedirectResponse $risposta): RedirectResponse => $this->avvisaSeGiornoChiuso($risposta, $create > 0 && $scadenza !== null ? Carbon::parse($scadenza) : null, null, $associazione->id);
        $annoSociale = AnnoSociale::per($associazione);

        if ($annoSociale->stagionale()) {
            $nome = ucfirst($annoSociale->nome()).' '.$annoSociale->etichetta($anno);
            $aperto = $annoSociale->sociale() ? 'aperto' : 'aperta';

            return $avvisa(redirect()
                ->route('apertura-anno.index', ['anno' => $anno])
                ->with('success', $create > 0
                    ? "{$nome} {$aperto}: generate {$create} quote per i soci attivi."
                    : "Nessuna quota da generare per {$annoSociale->conArticolo($anno)}: tutti i soci attivi hanno già la quota."));
        }

        return $avvisa(redirect()
            ->route('apertura-anno.index', ['anno' => $anno])
            ->with('success', $create > 0
                ? "Anno {$anno} aperto: generate {$create} quote per i soci attivi."
                : "Nessuna quota da generare per l'anno {$anno}: tutti i soci attivi hanno già la quota."));
    }

    /**
     * Anno richiesto (default: anno sociale prossimo), confinato a un range sensato.
     */
    private function annoRichiesto(mixed $input, int $default): int
    {
        $anno = is_numeric($input) ? (int) $input : $default;

        return ($anno >= 2000 && $anno <= 2100) ? $anno : $default;
    }

    private function associazioneCorrente(): ?Associazione
    {
        $id = session('associazione_id');

        return $id ? Associazione::query()->find($id) : null;
    }
}
