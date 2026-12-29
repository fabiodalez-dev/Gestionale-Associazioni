<?php

namespace App\Http\Controllers\Membri;

use App\Http\Controllers\Controller;
use App\Models\Appuntamento;
use App\Models\Associazione;
use App\Services\EventiVita\IcsService;
use App\Services\Segreteria\AppuntamentiSegreteria;
use App\Settings\AppuntamentiSettings;
use App\Support\SocioInPagina;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/** Appuntamenti con la segreteria nelle tre aree dei soci. Spenti, si vedono ancora quelli già presi. */
class AppuntamentiController extends Controller
{
    public function __construct(private readonly AppuntamentiSegreteria $appuntamenti) {}

    public function index(Request $request, ?Associazione $associazione = null): View
    {
        $pagina = SocioInPagina::da($request);
        $impostazioni = $pagina->associazione()->impostazioni(AppuntamentiSettings::class);
        $presi = $this->miei($pagina);
        abort_unless($impostazioni->attivi || $presi->isNotEmpty(), 404);

        return view('membri.appuntamenti', $pagina->vista() + [
            'impostazioni' => $impostazioni,
            'presi' => $presi,
            'posti' => $this->appuntamenti->delSocio($pagina->socio)->futuri()->count() < $impostazioni->massimo
                ? collect($this->appuntamenti->liberi($pagina->socio, $pagina->associazione()))->groupBy(fn (array $p): string => $p['inizio']->toDateString())
                : null,
        ]);
    }

    public function store(Request $request, ?Associazione $associazione = null): RedirectResponse
    {
        $pagina = SocioInPagina::da($request);
        abort_unless($pagina->associazione()->impostazioni(AppuntamentiSettings::class)->attivi, 404);
        $dati = $request->validate([
            'posto' => ['required', 'string', 'regex:/^[0-9a-f-]{36} \d{4}-\d\d-\d\d \d\d:\d\d$/'],
            'motivo' => ['nullable', 'string', 'max:500'],
        ], [], ['posto' => __('orario'), 'motivo' => __('motivo')]);
        [$fascia, $inizio] = explode(' ', $dati['posto'], 2);
        $preso = $this->appuntamenti->prenota($pagina, $fascia, $inizio, $dati['motivo'] ?? null);

        return redirect($pagina->rotta('appuntamenti'))->with('success', __('Appuntamento preso: :quando.', ['quando' => $preso->quando()]));
    }

    public function disdici(Request $request, ?Associazione $associazione = null): RedirectResponse
    {
        $pagina = SocioInPagina::da($request);
        $this->appuntamenti->disdici($this->mio($request, $pagina));

        return redirect($pagina->rotta('appuntamenti'))->with('success', __('Appuntamento disdetto.'));
    }

    public function calendario(Request $request, IcsService $ics, ?Associazione $associazione = null): Response
    {
        $pagina = SocioInPagina::da($request);

        return response($ics->vcalendar([$this->appuntamenti->voce($this->mio($request, $pagina), $pagina->associazione())]), 200, [
            'Content-Type' => 'text/calendar; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="appuntamento.ics"',
        ]);
    }

    private function mio(Request $request, SocioInPagina $pagina): Appuntamento
    {
        return $this->miei($pagina)->firstWhere('id', (string) $request->route('appuntamento')) ?? abort(404);
    }

    /** @return Collection<int, Appuntamento> quelli futuri scritti da chi guarda */
    private function miei(SocioInPagina $pagina): Collection
    {
        return $this->appuntamenti->delSocio($pagina->socio)->futuri()->with(['sede' => fn ($q) => $q->withoutGlobalScopes()])->orderBy('inizio')->get()
            ->filter(fn (Appuntamento $a): bool => $pagina->scrittaDaMe($a->account_id, $a->da_tutore))->values()->toBase();
    }
}
