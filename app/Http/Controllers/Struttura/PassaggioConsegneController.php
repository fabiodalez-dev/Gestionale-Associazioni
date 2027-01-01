<?php

namespace App\Http\Controllers\Struttura;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\Carica;
use App\Models\PassaggioConsegne;
use App\Models\Utente;
use App\Models\VocePassaggioConsegne;
use App\Services\Accesso\CambioCariche;
use App\Services\Struttura\LogoAssociazione;
use App\Services\Struttura\PassaggioDiConsegne;
use App\Support\OraItaliana;
use App\Support\RuoliAssociazione;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Passaggio di consegne del direttivo: apertura, lista da spuntare o passare, verbale in PDF. */
class PassaggioConsegneController extends Controller
{
    use AuthorizesRequests;

    /** Incarichi per cui i promemoria generali partono già scelti. */
    private const CON_FIRMA = ['presidente', 'vicepresidente', 'tesoriere', 'segretario'];

    public function __construct(private readonly PassaggioDiConsegne $consegne) {}

    public function index(): View
    {
        $this->authorize('viewAny', PassaggioConsegne::class);

        return view('struttura.passaggi-consegne.index', [
            'passaggi' => PassaggioConsegne::query()->orderBy('stato')->orderByDesc('data')->orderByDesc('created_at')
                ->withCount(['voci', 'voci as da_fare' => fn (Builder $q) => $q->where('esito', VocePassaggioConsegne::DA_FARE)])->paginate(30),
        ]);
    }

    public function create(Request $request): View
    {
        $this->authorize('create', PassaggioConsegne::class);
        $cariche = $this->cariche();
        $carica = $cariche->firstWhere('id', $request->query('carica'));
        $staff = $this->staff();

        return view('struttura.passaggi-consegne.create', [
            'cariche' => $cariche,
            'carica' => $carica,
            'staff' => $staff,
            // Le due schede non sono collegate: si propone l'utente con la stessa email
            'proposto' => filled($carica?->socio?->email) ? $staff->first(fn (Utente $u): bool => mb_strtolower($u->email) === mb_strtolower((string) $carica->socio->email)) : null,
            'conPromemoria' => $carica === null || in_array(mb_strtolower($carica->ruolo), self::CON_FIRMA, true),
        ]);
    }

    public function store(Request $request, CambioCariche $cambio): RedirectResponse
    {
        $this->authorize('create', PassaggioConsegne::class);
        $cariche = $this->cariche();
        $staff = $this->staff();
        $dati = $request->validate([
            'carica_id' => ['nullable', 'required_without:utente_id', Rule::in($cariche->modelKeys())],
            'utente_id' => ['nullable', Rule::in($staff->modelKeys())],
            'data' => ['required', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:2000'],
            'promemoria' => ['array'],
            'promemoria.*' => [Rule::in(array_keys(PassaggioDiConsegne::PROMEMORIA))],
        ], ['carica_id.required_without' => 'Scegli una carica, un utente del gestionale o tutti e due.'], ['carica_id' => 'carica', 'utente_id' => 'utente', 'data' => 'data']);
        $carica = $cariche->firstWhere('id', $dati['carica_id'] ?? null);
        $utente = $staff->firstWhere('id', $dati['utente_id'] ?? null);

        $aperto = PassaggioConsegne::query()->where('stato', PassaggioConsegne::APERTO)
            ->where(fn (Builder $q) => $q->where(fn (Builder $s) => $s->whereNotNull('socio_id')->where('socio_id', $carica?->socio_id))
                ->orWhere(fn (Builder $u) => $u->whereNotNull('utente_id')->where('utente_id', $utente?->id)))->first();
        if ($aperto !== null) {
            return redirect()->route('passaggi-consegne.show', $aperto)->with('warning', 'Per questa persona c\'è già un passaggio aperto: è questo.');
        }

        $passaggio = $this->consegne->apri($this->associazione($request)->id, [
            'socio_id' => $carica?->socio_id,
            'utente_id' => $utente?->id,
            'persona' => mb_substr($carica?->socio->nome_completo ?? $utente->nome_completo ?? 'Persona non più in archivio', 0, 200),
            'incarico' => mb_substr($carica->ruolo ?? implode(', ', array_map(RuoliAssociazione::label(...), $utente === null ? [] : $cambio->ruoli($utente))), 0, 200) ?: null,
            'data' => $dati['data'],
            'note' => $dati['note'] ?? null,
        ], array_values($dati['promemoria'] ?? []));

        return redirect()->route('passaggi-consegne.show', $passaggio)->with('success', 'Passaggio aperto: ecco che cosa ha in mano. Niente è ancora cambiato.');
    }

    public function show(PassaggioConsegne $passaggio): View
    {
        $this->authorize('view', $passaggio);
        $utente = $passaggio->utente()->withoutGlobalScopes()->first();
        $voci = $passaggio->voci()->get();

        return view('struttura.passaggi-consegne.show', [
            'passaggio' => $passaggio,
            'utente' => $utente,
            'voci' => $voci->groupBy('tipo')->sortBy(fn ($_, string $tipo): int => (int) array_search($tipo, array_keys(VocePassaggioConsegne::TIPI), true)),
            'collegamenti' => $voci->mapWithKeys(fn (VocePassaggioConsegne $v): array => [$v->id => $this->collegamento($v)]),
            'mancano' => $voci->where('esito', VocePassaggioConsegne::DA_FARE)->count(),
            'passabili' => array_keys(PassaggioDiConsegne::CON_RESPONSABILE),
            'riceventi' => $passaggio->chiuso() ? collect() : $this->consegne->riceventi($passaggio),
            'puoTogliereAccesso' => $utente !== null && Gate::allows('assegnaRuoli', $utente),
        ]);
    }

    public function aggiorna(PassaggioConsegne $passaggio): RedirectResponse
    {
        $this->authorize('update', $passaggio);
        $nuove = $this->consegne->aggiorna($passaggio);

        return $this->torna($passaggio, match ($nuove) {
            0 => 'Elenco aggiornato: niente di nuovo da fare.',
            1 => 'Elenco aggiornato: una voce nuova da fare.',
            default => 'Elenco aggiornato: '.$nuove.' voci nuove da fare.',
        });
    }

    public function aggiungi(Request $request, PassaggioConsegne $passaggio): RedirectResponse
    {
        $this->authorize('update', $passaggio);
        $dati = $request->validate(['titolo' => ['required', 'string', 'max:255'], 'dettaglio' => ['nullable', 'string', 'max:255']], [], ['titolo' => 'cosa']);
        $this->consegne->aggiungi($passaggio, $dati['titolo'], $dati['dettaglio'] ?? null);

        return $this->torna($passaggio, 'Voce aggiunta.');
    }

    public function segna(Request $request, PassaggioConsegne $passaggio, string $voce): RedirectResponse
    {
        $this->authorize('update', $passaggio);
        $dati = $request->validate([
            'esito' => ['required', Rule::in([VocePassaggioConsegne::DA_FARE, VocePassaggioConsegne::FATTA, VocePassaggioConsegne::NON_SERVE])],
            'nota' => ['nullable', 'string', 'max:500'],
        ]);
        $this->consegne->segna($passaggio->voci()->findOrFail($voce), $dati['esito'], $dati['nota'] ?? null, $request->user());

        return $this->torna($passaggio, 'Voce aggiornata.');
    }

    public function passa(Request $request, PassaggioConsegne $passaggio): RedirectResponse
    {
        $this->authorize('update', $passaggio);
        $riceventi = $this->consegne->riceventi($passaggio);
        $dati = $request->validate([
            'a' => ['required', Rule::in($riceventi->pluck('id')->all())],
            'voci' => ['required', 'array', 'min:1', 'max:500'],
            'voci.*' => ['uuid'],
        ], ['a.required' => 'Scegli a chi passare le voci.', 'a.in' => 'Questa persona non ha accesso al gestionale.', 'voci.required' => 'Spunta almeno una voce da passare.']);
        $a = $riceventi->firstWhere('id', $dati['a']);
        $esito = $this->consegne->passa($passaggio, array_values($dati['voci']), $a, $request->user());

        $risposta = redirect()->route('passaggi-consegne.show', $passaggio);
        if ($esito['passate'] > 0) {
            $risposta->with('success', ($esito['passate'] === 1 ? 'Una voce passata' : $esito['passate'].' voci passate').' a '.$a->nome_completo.'. Non partono avvisi: diglielo tu.');
        }

        return $esito['no'] === [] ? $risposta : $risposta->with('warning', 'Non passate: '.implode('; ', $esito['no']).'.');
    }

    /** Mette l'ultimo giorno di accesso: solo con la spunta di conferma e per chi può cambiare i ruoli. */
    public function accesso(Request $request, PassaggioConsegne $passaggio): RedirectResponse
    {
        $this->authorize('update', $passaggio);
        $utente = $passaggio->utente()->withoutGlobalScopes()->firstOrFail();
        Gate::authorize('assegnaRuoli', $utente);
        $dati = $request->validate([
            'fino' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.now('Europe/Rome')->toDateString()],
            'conferma' => ['accepted'],
        ], [
            'fino.after_or_equal' => 'L\'accesso può finire oggi o un altro giorno, non nel passato.',
            'conferma.accepted' => 'Senza la spunta di conferma l\'accesso resta com\'è.',
        ], ['fino' => 'ultimo giorno']);
        $this->consegne->terminaAccesso($passaggio->voci()->where('tipo', 'accesso')->where('riferimento_id', $utente->id)->firstOrFail(), $utente, $dati['fino'], $request->user());

        return $this->torna($passaggio, 'Fatto: '.$passaggio->persona.' entra ancora fino al '.date('d/m/Y', (int) strtotime($dati['fino'])).' compreso.');
    }

    public function chiudi(Request $request, PassaggioConsegne $passaggio): RedirectResponse
    {
        $this->authorize('update', $passaggio);
        $mancano = $this->consegne->chiudi($passaggio, $request->user());

        return $mancano === 0
            ? $this->torna($passaggio, 'Passaggio chiuso. Il verbale è pronto da scaricare e firmare.')
            : redirect()->route('passaggi-consegne.show', $passaggio)->with('warning', $mancano === 1 ? 'Manca ancora una voce: sistemala, passala o segna che non serve.' : 'Mancano ancora '.$mancano.' voci: sistemale, passale o segna che non servono.');
    }

    public function pdf(Request $request, PassaggioConsegne $passaggio): Response
    {
        $this->authorize('view', $passaggio);
        $associazione = $this->associazione($request);

        return Pdf::loadView('struttura.passaggi-consegne.pdf', [
            'passaggio' => $passaggio,
            'voci' => $passaggio->voci()->get()->groupBy('tipo'),
            'associazione' => $associazione,
            'logoImg' => app(LogoAssociazione::class)->imgPdf($associazione, 'height:50px; width:auto;'),
        ])->setOption(['isRemoteEnabled' => false, 'isFontSubsettingEnabled' => true])->setPaper('a4')
            ->download('passaggio-consegne-'.Str::slug($passaggio->persona).'-'.$passaggio->data->format('Y-m-d').'.pdf');
    }

    public function destroy(PassaggioConsegne $passaggio): RedirectResponse
    {
        $this->authorize('delete', $passaggio);
        $passaggio->delete();

        return redirect()->route('passaggi-consegne.index')->with('success', 'Passaggio eliminato. Ciò che era già passato resta alle nuove persone.');
    }

    /** Pagina dove sistemare la voce, finché è da fare. */
    private function collegamento(VocePassaggioConsegne $voce): ?string
    {
        if ($voce->esito !== VocePassaggioConsegne::DA_FARE) {
            return null;
        }

        return match ($voce->tipo) {
            'accesso' => Gate::allows('gestisciRuoli', Utente::class) ? route('ruoli.index') : null,
            'scadenza' => route('scadenze.index'),
            'attivita' => route('attivita-admin.index'),
            'progetto' => route('progetti.show', $voce->riferimento_id),
            'trattativa' => route('crm.index'),
            'procedura' => route('manuale.show', $voce->riferimento_id),
            'richiesta' => route('segreteria.show', $voce->riferimento_id),
            'prestito' => route('prestiti.index'),
            'materiale' => route('materiale.index'),
            'firma' => route('verbali.index'),
            default => null,
        };
    }

    /**
     * Cariche in corso, o finite da meno di un anno.
     *
     * @return Collection<int, Carica>
     */
    private function cariche(): Collection
    {
        return Carica::query()->whereHas('socio')->with('socio')
            ->where(fn (Builder $q) => $q->whereNull('fine')->orWhereDate('fine', '>=', OraItaliana::giorno()->subYear()->toDateString()))
            ->orderBy('ruolo')->orderBy('inizio')->get();
    }

    /** @return Collection<int, Utente> */
    private function staff(): Collection
    {
        return Utente::query()->where('associazione_id', session('associazione_id'))->where('ruolo', '!=', Utente::RUOLO_SUPER_ADMIN)
            ->orderBy('nome')->orderBy('cognome')->get();
    }

    private function torna(PassaggioConsegne $passaggio, string $messaggio): RedirectResponse
    {
        return redirect()->route('passaggi-consegne.show', $passaggio)->with('success', $messaggio);
    }

    private function associazione(Request $request): Associazione
    {
        return Associazione::query()->findOrFail(session('associazione_id') ?? $request->user()?->associazione_id);
    }
}
