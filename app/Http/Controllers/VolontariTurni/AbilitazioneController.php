<?php

namespace App\Http\Controllers\VolontariTurni;

use App\Http\Controllers\Controller;
use App\Models\Abilitazione;
use App\Models\Istruttore;
use App\Models\Socio;
use App\Models\TipoAbilitazione;
use App\Services\VolontariTurni\Abilitazioni;
use App\Support\OraItaliana;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** «Chi può fare cosa» e abilitazioni di ogni persona. */
class AbilitazioneController extends Controller
{
    use AuthorizesRequests;

    private const PER_PAGINA = 50;

    public function index(Request $request, Abilitazioni $abilitazioni): View
    {
        $this->authorize('viewAny', Abilitazione::class);

        $tipi = $this->tipi();
        $cerca = mb_strtolower(trim((string) $request->query('cerca', '')));
        $tipo = $tipi->firstWhere('id', $request->query('tipo'));
        $daSistemare = $request->boolean('da_sistemare');

        $righe = $abilitazioni->tabella()
            ->when($cerca !== '', fn ($r) => $r->filter(fn (array $x) => str_contains(mb_strtolower($x['persona']->nome.' '.$x['persona']->cognome.' '.$x['persona']->nome), $cerca)))
            ->when($tipo !== null, fn ($r) => $r->filter(fn (array $x) => isset($x['valide'][$tipo->id])))
            ->when($daSistemare, fn ($r) => $r->filter(fn (array $x) => $x['mancano'] !== []));
        $pagina = LengthAwarePaginator::resolveCurrentPage();

        return view('volontari-turni.abilitazioni.index', [
            'tipi' => $tipi,
            'righe' => (new LengthAwarePaginator($righe->forPage($pagina, self::PER_PAGINA)->values(), $righe->count(), self::PER_PAGINA, $pagina, ['path' => $request->url()]))->withQueryString(),
            'cerca' => (string) $request->query('cerca', ''),
            'tipo' => $tipo?->id,
            'daSistemare' => $daSistemare,
        ]);
    }

    public function socio(Socio $socio): View
    {
        $this->authorize('viewAny', Abilitazione::class);

        return $this->scheda($socio);
    }

    /** L'istruttore che è anche socio ha una scheda sola, quella del socio. */
    public function istruttore(Istruttore $istruttore): View
    {
        $this->authorize('viewAny', Abilitazione::class);
        $this->authorize('view', $istruttore);

        return $this->scheda($this->personaDi($istruttore), $istruttore);
    }

    public function storeSocio(Request $request, Socio $socio): RedirectResponse
    {
        return $this->registra($request, $socio);
    }

    public function storeIstruttore(Request $request, Istruttore $istruttore): RedirectResponse
    {
        $this->authorize('view', $istruttore);

        return $this->registra($request, $this->personaDi($istruttore));
    }

    public function destroy(Abilitazione $abilitazione): RedirectResponse
    {
        $this->authorize('delete', $abilitazione);
        $abilitazione->delete();

        return back()->with('success', 'Abilitazione eliminata.');
    }

    /** Il suo socio, anche se è nel cestino o in un'altra sede: le abilitazioni restano in una scheda sola. */
    private function personaDi(Istruttore $istruttore): Socio|Istruttore
    {
        return $istruttore->socio()->withoutGlobalScope('sede')->withTrashed()->first() ?? $istruttore;
    }

    private function scheda(Socio|Istruttore $persona, ?Istruttore $istruttore = null): View
    {
        $socio = $persona instanceof Socio;

        return view('volontari-turni.abilitazioni.persona', [
            'persona' => $persona,
            'registra' => $istruttore === null ? route('abilitazioni.socio.store', $persona) : route('abilitazioni.istruttore.store', $istruttore),
            'tipi' => $this->tipi(),
            'abilitazioni' => Abilitazione::query()->with(['tipo', 'media'])
                // Dalla pagina dell'istruttore l'accesso è già controllato
                ->when($istruttore !== null, fn ($q) => $q->withoutGlobalScope('sede'))
                ->where($socio ? 'socio_id' : 'istruttore_id', $persona->id)
                ->when(! Gate::allows('riservate', Abilitazione::class), fn ($q) => $q->whereHas('tipo', fn ($t) => $t->where('riservata', false)))
                ->orderByDesc('conseguita_il')->get(),
        ]);
    }

    private function registra(Request $request, Socio|Istruttore $persona): RedirectResponse
    {
        $this->authorize('create', Abilitazione::class);
        $dati = $request->validate([
            'tipo_id' => ['required', 'uuid'],
            'conseguita_il' => ['required', 'date_format:Y-m-d', 'after:1950-01-01', 'before_or_equal:'.OraItaliana::oggi()->toDateString()],
            'scade_il' => ['nullable', 'date_format:Y-m-d', 'after:conseguita_il', 'before:2100-01-01'],
            'ente' => ['nullable', 'string', 'max:200'],
        ], attributes: ['tipo_id' => 'abilitazione', 'conseguita_il' => 'data', 'scade_il' => 'scadenza']);
        $tipo = $this->tipi()->firstWhere('id', $dati['tipo_id'])
            ?? throw ValidationException::withMessages(['tipo_id' => 'Scegli un\'abilitazione dall\'elenco.']);

        $chi = $persona instanceof Socio ? ['socio_id' => $persona->id] : ['istruttore_id' => $persona->id];
        if (Abilitazione::query()->withoutGlobalScope('sede')->where($chi)->where('tipo_id', $tipo->id)->whereDate('conseguita_il', $dati['conseguita_il'])->exists()) {
            throw ValidationException::withMessages(['conseguita_il' => 'È già registrata con questa data.']);
        }
        Abilitazione::query()->create($chi + [
            'associazione_id' => $persona->associazione_id,
            'tipo_id' => $tipo->id,
            'conseguita_il' => $dati['conseguita_il'],
            'scade_il' => $dati['scade_il'] ?? ($tipo->durata_mesi === null ? null : Carbon::parse($dati['conseguita_il'])->addMonthsNoOverflow($tipo->durata_mesi)->toDateString()),
            // Di un controllo riservato si tiene solo la data e chi l'ha fatto
            'ente' => $tipo->riservata ? null : ($dati['ente'] ?? null),
            'registrata_da' => (string) $request->user()?->nome_completo,
        ]);

        return back()->with('success', 'Abilitazione registrata.');
    }

    /**
     * Tipi che l'utente può vedere e registrare.
     *
     * @return Collection<int, TipoAbilitazione>
     */
    private function tipi(): Collection
    {
        return TipoAbilitazione::query()
            ->when(! Gate::allows('riservate', Abilitazione::class), fn ($q) => $q->where('riservata', false))
            ->orderBy('nome')->get();
    }
}
