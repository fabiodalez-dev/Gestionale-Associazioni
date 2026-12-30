<?php

namespace App\Http\Controllers\VolontariTurni;

use App\Http\Controllers\Controller;
use App\Http\Requests\VolontariTurni\RegistraPresenzeRequest;
use App\Http\Requests\VolontariTurni\StoreTurnoRequest;
use App\Models\Associazione;
use App\Models\Evento;
use App\Models\Mansione;
use App\Models\Progetto;
use App\Models\ScambioTurno;
use App\Models\Socio;
use App\Models\Spazio;
use App\Models\Turno;
use App\Models\TurnoAssegnazione;
use App\Services\VolontariTurni\Abilitazioni;
use App\Services\VolontariTurni\CandidaturaService;
use App\Services\VolontariTurni\PostiTurnoService;
use App\Services\VolontariTurni\RegistroOreService;
use App\Services\VolontariTurni\RegistroVolontari;
use App\Services\VolontariTurni\SostituzioniTurno;
use App\Services\VolontariTurni\SuggerimentiVolontari;
use App\Settings\VolontariatoSettings;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Pianificazione turni lato admin (f.3 del piano "Organizzazione 3"):
 * lista, vista per evento, dettaglio con assegnazione volontari (suggeriti
 * per mansione e disponibilità), gestione assegnazioni e registrazione
 * presenze a fine turno (f.5).
 */
class TurnoController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly SuggerimentiVolontari $suggerimenti,
        private readonly RegistroOreService $registro,
        private readonly CandidaturaService $candidature,
        private readonly PostiTurnoService $posti,
        private readonly Abilitazioni $abilitazioni,
        private readonly SostituzioniTurno $sostituzioni,
        private readonly RegistroVolontari $registroVolontari,
    ) {}

    public function index(Request $request): View
    {
        $this->authorize('viewAny', Turno::class);

        $stato = (string) $request->query('stato', 'all');
        $eventoId = (string) $request->query('evento', '');

        $turni = Turno::query()
            ->with(['mansione:id,nome', 'evento:id,titolo', 'spazio:id,nome'])
            ->withCount([
                'assegnazioni as confermati_count' => fn ($q) => $q->where('stato', TurnoAssegnazione::STATO_CONFERMATO),
                'assegnazioni as proposti_count' => fn ($q) => $q->where('stato', TurnoAssegnazione::STATO_PROPOSTO),
            ])
            // I turni-contenitore delle ore manuali non sono pianificazione.
            ->where('titolo', 'not like', RegistroOreService::PREFISSO_MANUALE.'%')
            ->when(in_array($stato, Turno::STATI, true), fn ($q) => $q->where('stato', $stato))
            ->when($eventoId !== '' && Evento::query()->whereKey($eventoId)->exists(),
                fn ($q) => $q->where('evento_id', $eventoId))
            ->orderByDesc('data')
            ->orderBy('ora_inizio')
            ->paginate(25)
            ->withQueryString();

        return view('volontari-turni.turni.index', [
            'turni' => $turni,
            'stato' => $stato,
            'eventoId' => $eventoId,
            'eventi' => Evento::query()->orderByDesc('data_evento')->limit(100)->get(['id', 'titolo', 'data_evento']),
        ]);
    }

    public function create(): View
    {
        $this->authorize('create', Turno::class);

        return view('volontari-turni.turni.create', $this->datiForm());
    }

    public function store(StoreTurnoRequest $request): RedirectResponse
    {
        $this->authorize('create', Turno::class);

        $turno = Turno::create($request->datiTurno());

        return redirect()
            ->route('turni.show', $turno)
            ->with('success', 'Turno creato.');
    }

    public function show(Turno $turno): View
    {
        $this->authorize('view', $turno);

        $turno->load([
            'mansione', 'evento', 'spazio', 'progetto',
            'assegnazioni.socio:id,nome,cognome,numero_socio,email',
        ]);

        $suggeriti = $this->suggerimenti->perTurno($turno);
        $persone = array_values(array_unique([...$suggeriti->pluck('socio.id')->all(), ...$turno->assegnazioni->pluck('socio_id')->all()]));

        return view('volontari-turni.turni.show', [
            'turno' => $turno,
            'suggeriti' => $suggeriti,
            'mancano' => $this->abilitazioni->perTurno($turno, $persone),
            'fuoriRegistro' => $this->registroVolontari->perTurno($turno, $persone),
            'durataOre' => $turno->durataOre(),
            'scambi' => $this->sostituzioni->delTurno($turno),
            'daVerificare' => fn (ScambioTurno $s): bool => $this->sostituzioni->copertureDaVerificare($s),
        ]);
    }

    public function edit(Turno $turno): View
    {
        $this->authorize('update', $turno);

        return view('volontari-turni.turni.edit', $this->datiForm() + ['turno' => $turno]);
    }

    public function update(StoreTurnoRequest $request, Turno $turno): RedirectResponse
    {
        $this->authorize('update', $turno);

        $turno->update($request->datiTurno());

        return redirect()
            ->route('turni.show', $turno)
            ->with('success', 'Turno aggiornato.');
    }

    public function destroy(Turno $turno): RedirectResponse
    {
        $this->authorize('delete', $turno);

        DB::transaction(function () use ($turno): void {
            foreach ($turno->assegnazioni()->withoutGlobalScopes()->get() as $assegnazione) {
                $this->sostituzioni->ferma($assegnazione, 'Il turno «'.$turno->titolo.'» è stato tolto dal programma.');
            }
            $turno->delete();
        });

        return redirect()
            ->route('turni.index')
            ->with('success', 'Turno eliminato.');
    }

    /**
     * Assegna un socio al turno (proposto o confermato a discrezione admin).
     */
    public function assegna(Request $request, Turno $turno): RedirectResponse
    {
        $this->authorize('update', $turno);

        $validated = $request->validate([
            'socio_id' => ['required', 'uuid'],
            'conferma' => ['nullable', 'boolean'],
        ]);

        $socio = Socio::query()->find($validated['socio_id']);
        if ($socio === null) {
            return back()->with('error', 'Socio non valido.');
        }

        $stato = $request->boolean('conferma')
            ? TurnoAssegnazione::STATO_CONFERMATO
            : TurnoAssegnazione::STATO_PROPOSTO;
        $scoperto = $stato === TurnoAssegnazione::STATO_CONFERMATO && $this->registroVolontari->daVerificarePrima($turno, $socio->id);
        if ($scoperto && ! $request->boolean('copertura_verificata')) {
            return $this->chiediCopertura($turno, $socio, route('turni.assegna', $turno), ['socio_id' => $socio->id, 'conferma' => 1]);
        }

        // Check posti + create/update serializzati sul mutex per-turno
        // (stesso helper dell'auto-candidatura): niente sovra-assegnazione
        // se due operatori — o un operatore e un socio — agiscono in parallelo.
        try {
            $assegnazione = $this->posti->occupa(
                $turno,
                $validated['socio_id'],
                $stato,
                richiediApertura: false,
                aggiornaSeAttivo: true,
            );
        } catch (ValidationException $e) {
            return back()->with('error', $e->validator->errors()->first('turno') ?: 'Non ci sono posti disponibili.');
        }
        if ($scoperto) {
            $this->annotaCopertura($assegnazione);
        }

        return redirect()
            ->route('turni.show', $turno)
            ->with('success', 'Volontario assegnato.')
            ->with('warning', $this->avviso($turno, $socio));
    }

    /**
     * Conferma una candidatura proposta.
     */
    public function conferma(Request $request, Turno $turno, TurnoAssegnazione $assegnazione): RedirectResponse
    {
        $this->authorize('update', $turno);
        abort_unless($assegnazione->turno_id === $turno->id, 404);

        $scoperto = ! $assegnazione->isConfermata() && $this->registroVolontari->daVerificarePrima($turno, $assegnazione->socio_id);
        if ($scoperto && ! $request->boolean('copertura_verificata')) {
            return $this->chiediCopertura($turno, $assegnazione->socio, route('turni.conferma', [$turno, $assegnazione]));
        }

        // Conferma serializzata sul mutex per-turno: il ricontrollo posti
        // avviene DENTRO il lock (vedi PostiTurnoService::conferma).
        try {
            $this->posti->conferma($turno, $assegnazione);
        } catch (ValidationException $e) {
            return back()->with('error', $e->validator->errors()->first('turno') ?: 'Non ci sono posti disponibili per confermare.');
        }
        if ($scoperto) {
            $this->annotaCopertura($assegnazione);
        }

        return back()->with('success', 'Candidatura confermata.')
            ->with('warning', $assegnazione->socio === null ? null : $this->avviso($turno, $assegnazione->socio));
    }

    /**
     * Rimuove (rinuncia lato admin) un'assegnazione: lo slot torna libero.
     */
    public function rimuovi(Turno $turno, TurnoAssegnazione $assegnazione): RedirectResponse
    {
        $this->authorize('update', $turno);
        abort_unless($assegnazione->turno_id === $turno->id, 404);

        $this->candidature->rinuncia($assegnazione, 'Rimosso dall\'organizzazione');

        return back()->with('success', 'Volontario rimosso dal turno.');
    }

    /** L'organizzazione approva o rifiuta il passaggio di un turno. */
    public function scambio(Request $request, Turno $turno, ScambioTurno $scambio): RedirectResponse
    {
        $this->authorize('update', $turno);
        abort_unless($scambio->assegnazione?->turno_id === $turno->id, 404);
        ['approva' => $approva, 'sostituto' => $sostituto] = $request->validate(['approva' => ['required', 'boolean'], 'sostituto' => ['required', 'uuid']]);
        $scoperto = $approva && $this->sostituzioni->copertureDaVerificare($scambio);
        $this->sostituzioni->decidi($scambio, (bool) $approva, $sostituto);
        if ($scoperto) {
            $this->annotaCopertura($turno, 'Passaggio del turno approvato con la copertura assicurativa da verificare');
        }

        return redirect()->route('turni.show', $turno)->with('success', $approva ? 'Turno passato.' : 'Passaggio rifiutato: i turni restano come prima.');
    }

    /**
     * Registra le presenze a fine turno: ore effettive nel registro (f.5).
     */
    public function registraPresenze(RegistraPresenzeRequest $request, Turno $turno): RedirectResponse
    {
        $this->authorize('update', $turno);

        $registrate = $this->registro->registraPresenze($turno, $request->orePerAssegnazione());

        return redirect()
            ->route('turni.show', $turno)
            ->with('success', "Presenze registrate ({$registrate}).");
    }

    /**
     * Il turno vuole persone già assicurate: si conferma lo stesso, ma scegliendolo.
     * Che cosa manca nel registro lo dice solo l'avviso di chi può leggerlo.
     *
     * @param  array<string, string|int>  $campi
     */
    private function chiediCopertura(Turno $turno, ?Socio $socio, string $url, array $campi = []): RedirectResponse
    {
        return redirect()->route('turni.show', $turno)->with('copertura', ['nome' => $socio->nome_completo ?? 'questa persona', 'url' => $url, 'campi' => $campi]);
    }

    /** Resta scritto chi ha confermato una persona con la copertura da verificare. */
    private function annotaCopertura(Turno|TurnoAssegnazione $su, string $testo = 'Confermato con la copertura assicurativa da verificare'): void
    {
        activity()->performedOn($su)->causedBy(auth()->user())->event('updated')->log($testo);
    }

    /** Abilitazioni che mancano e registro dei volontari: avvisano, non bloccano. */
    private function avviso(Turno $turno, Socio $socio): ?string
    {
        return implode(' ', array_filter([$this->abilitazioni->avviso($turno, $socio), $this->registroVolontari->avviso($turno, $socio)])) ?: null;
    }

    /**
     * @return array<string, mixed>
     */
    private function datiForm(): array
    {
        return [
            'mansioni' => Mansione::query()->orderBy('nome')->get(['id', 'nome']),
            'eventi' => Evento::query()->orderByDesc('data_evento')->limit(100)->get(['id', 'titolo', 'data_evento']),
            'spazi' => Spazio::query()->where('attivo', true)->orderBy('nome')->get(['id', 'nome']),
            // f.14 piano "Organizzazione 3": progetti del tenant per la select sul turno
            'progetti' => Progetto::query()->orderBy('nome')->get(['id', 'nome']),
            'copertura' => Associazione::query()->find(Turno::currentAssociazioneId())?->impostazioni(VolontariatoSettings::class)->copertura_turni ?? false,
        ];
    }
}
