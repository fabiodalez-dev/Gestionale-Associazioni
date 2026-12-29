<?php

namespace App\Http\Controllers\Membri;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Segreteria\RichiestaSegreteriaController;
use App\Models\Associazione;
use App\Models\MessaggioSegreteria;
use App\Models\RichiestaSegreteria;
use App\Services\Segreteria\RichiesteSegreteria;
use App\Settings\SegreteriaSettings;
use App\Support\SocioInPagina;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * «Scrivi alla segreteria» nelle tre aree dei soci. Spenta, si leggono e si
 * continuano solo le richieste già fatte.
 */
class SegreteriaController extends Controller
{
    public function __construct(private readonly RichiesteSegreteria $richieste) {}

    public function index(Request $request, ?Associazione $associazione = null): View
    {
        $pagina = SocioInPagina::da($request);
        $impostazioni = $pagina->associazione()->impostazioni(SegreteriaSettings::class);
        $richieste = $this->richieste->di($pagina)->with(['messaggi' => fn ($q) => $q->withoutGlobalScopes(), 'messaggi.media'])
            ->orderByRaw("stato = 'chiusa'")->orderByDesc('ultimo_messaggio_il')->paginate(10);
        abort_unless($impostazioni->attiva || $richieste->total() > 0, 404);

        return view('membri.segreteria', $pagina->vista() + [
            'richieste' => $richieste,
            'impostazioni' => $impostazioni,
            'argomenti' => RichiestaSegreteria::ARGOMENTI,
            'stati' => RichiestaSegreteria::STATI,
        ]);
    }

    public function store(Request $request, ?Associazione $associazione = null): RedirectResponse
    {
        $pagina = SocioInPagina::da($request);
        abort_unless($pagina->associazione()->impostazioni(SegreteriaSettings::class)->attiva, 404);
        $dati = $request->validate([
            'argomento' => ['required', Rule::in(array_keys(RichiestaSegreteria::ARGOMENTI))],
            'oggetto' => ['required', 'string', 'max:150'],
        ] + RichiestaSegreteriaController::MESSAGGIO, [], ['argomento' => __('argomento'), 'oggetto' => __('oggetto'), 'testo' => __('messaggio'), 'file' => __('allegato')]);

        $richiesta = $this->richieste->apri($pagina, $dati, $request->file('file'));

        return $richiesta === null
            ? redirect($pagina->rotta('segreteria'))->withInput($request->except('file'))->with('warning', __('Hai già :numero richieste aperte: aspetta una risposta o scrivi in una di quelle.', ['numero' => RichiesteSegreteria::APERTE]))
            : redirect($pagina->rotta('segreteria'))->with('success', __('Messaggio inviato: la segreteria ti risponderà qui e per email.'));
    }

    public function rispondi(Request $request, ?Associazione $associazione = null): RedirectResponse
    {
        $pagina = SocioInPagina::da($request);
        $richiesta = $this->richieste->di($pagina)->findOrFail((string) $request->route('richiesta'));
        $dati = $request->validate(RichiestaSegreteriaController::MESSAGGIO, [], ['testo' => __('messaggio'), 'file' => __('allegato')]);
        $this->richieste->aggiungi($richiesta, $pagina->nome(), $dati['testo'], $request->file('file'));

        return redirect($pagina->rotta('segreteria'))->with('success', __('Messaggio inviato: la segreteria ti risponderà qui e per email.'));
    }

    public function file(Request $request, ?Associazione $associazione = null): StreamedResponse
    {
        $pagina = SocioInPagina::da($request);
        $messaggio = MessaggioSegreteria::query()->withoutGlobalScopes()->whereIn('richiesta_id', $this->richieste->di($pagina)->select('id'))
            ->findOrFail((string) $request->route('messaggio'));

        return RichiestaSegreteriaController::scarica($messaggio);
    }
}
