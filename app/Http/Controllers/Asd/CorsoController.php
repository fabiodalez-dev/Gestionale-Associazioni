<?php

namespace App\Http\Controllers\Asd;

use App\Http\Controllers\Controller;
use App\Http\Requests\Asd\CorsoRequest;
use App\Http\Requests\Asd\LezioniCorsoRequest;
use App\Models\Corso;
use App\Models\Evento;
use App\Models\IscrizioneCorso;
use App\Models\Istruttore;
use App\Models\PeriodoCorso;
use App\Models\PianoAbbonamento;
use App\Models\Sede;
use App\Services\Asd\CorsiService;
use App\Services\Asd\PeriodiCentroEstivo;
use App\Services\Tessere\AnnoSociale;
use App\Support\OraItaliana;
use App\Support\ParolaDocente;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Corsi e centri estivi (modalità ASD/SSD, issue #83): elenco con filtri,
 * scheda con lezioni, iscritti e piani, generazione delle lezioni
 * settimanali. Permessi del modulo corsi (CorsoPolicy).
 */
class CorsoController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly CorsiService $corsi,
        private readonly PeriodiCentroEstivo $periodiCentro,
    ) {}

    public function index(Request $request): View
    {
        $this->authorize('viewAny', Corso::class);

        $stato = (string) $request->query('stato', '');
        $tipo = (string) $request->query('tipo', '');
        $cerca = trim((string) $request->query('cerca', ''));

        $corsi = Corso::query()
            ->with('sede:id,nome')
            // Posti del corso intero, come CorsiService::postiOccupati(): anche
            // gli iscritti fuori dal perimetro di sede dell'utente occupano posto
            ->withCount([
                'iscrizioni as iscritti_count' => fn (Builder $q) => $q->withoutGlobalScopes()->whereIn('stato', IscrizioneCorso::STATI_OCCUPANO_POSTO),
                'iscrizioni as in_attesa_count' => fn (Builder $q) => $q->withoutGlobalScopes()->where('stato', IscrizioneCorso::STATO_LISTA_ATTESA),
                'lezioni',
            ])
            ->when(array_key_exists($stato, Corso::STATI), fn (Builder $q) => $q->where('stato', $stato))
            ->when($stato === '', fn (Builder $q) => $q->where('stato', '!=', Corso::STATO_ARCHIVIATO))
            ->when(array_key_exists($tipo, Corso::TIPI), fn (Builder $q) => $q->where('tipo', $tipo))
            ->when($cerca !== '', function (Builder $q) use ($cerca): void {
                $like = '%'.addcslashes($cerca, '%_\\').'%';
                $q->where(fn (Builder $w) => $w->where('nome', 'like', $like)->orWhere('disciplina', 'like', $like));
            })
            ->orderBy('nome')
            ->paginate(50)
            ->withQueryString();

        return view('asd.corsi.index', [
            'corsi' => $corsi,
            'stato' => $stato,
            'tipo' => $tipo,
            'cerca' => $cerca,
            'annoSociale' => AnnoSociale::delTenant(),
        ]);
    }

    public function create(): View
    {
        $this->authorize('create', Corso::class);

        return view('asd.corsi.form', [
            'corso' => new Corso(['stagione' => AnnoSociale::delTenant()->corrente()]),
            'sedi' => Sede::query()->orderBy('nome')->get(),
            'annoSociale' => AnnoSociale::delTenant(),
        ]);
    }

    public function store(CorsoRequest $request): RedirectResponse
    {
        $this->authorize('create', Corso::class);

        $corso = Corso::query()->create($request->validated() + [
            'associazione_id' => Corso::currentAssociazioneId(),
        ]);

        return redirect()->route('corsi.show', $corso)->with('success', 'Corso creato. Ora puoi generare le lezioni e aggiungere i piani.');
    }

    public function show(Corso $corso): View
    {
        $this->authorize('view', $corso);

        $iscrizioni = $corso->iscrizioni()
            ->with(['socio:id,nome,cognome,numero_socio', 'piano:id,nome,tipo', 'quota:id,importo,data_pagamento,stato',
                'quote:id,importo,data_pagamento,data_scadenza,riferimento_type,riferimento_id,created_at', 'servizi:id,iscrizione_id,nome', 'periodiScelti'])
            ->get()
            ->sortBy(fn (IscrizioneCorso $i) => [
                array_search($i->stato, array_keys(IscrizioneCorso::STATI), true),
                $i->stato === IscrizioneCorso::STATO_LISTA_ATTESA ? $i->created_at?->timestamp : 0,
                mb_strtolower(($i->socio->cognome ?? '').' '.($i->socio->nome ?? '')),
            ])
            ->values();

        $prossimeLezioni = $corso->lezioni()
            ->with(['istruttore' => fn ($q) => $q->withTrashed()->select('id', 'nome', 'cognome')])
            ->where('data_evento', '>=', OraItaliana::adesso()->startOfDay())
            ->orderBy('data_evento')
            ->limit(8)
            ->get();

        // Periodi datati (centri estivi) con gli iscritti che occupano un posto
        $periodi = $corso->periodi()->get();
        $postiPeriodi = $periodi->mapWithKeys(fn (PeriodoCorso $p): array => [$p->id => $this->periodiCentro->postiOccupati($p)]);

        return view('asd.corsi.show', [
            'corso' => $corso->load('sede:id,nome'),
            'periodi' => $periodi,
            'postiPeriodi' => $postiPeriodi,
            'iscrizioni' => $iscrizioni,
            'postiOccupati' => $this->corsi->postiOccupati($corso),
            'prossimeLezioni' => $prossimeLezioni,
            'totaleLezioni' => $corso->lezioni()->count(),
            // Istruttori assegnati (fase 4): nomi per chi vede il corso, tariffe solo nella scheda istruttore
            'istruttori' => Istruttore::query()
                ->whereIn('id', $corso->assegnazioniIstruttori()->select('istruttore_id'))
                ->orderBy('cognome')
                ->orderBy('nome')
                ->get(['id', 'nome', 'cognome', 'qualifica', 'attivo']),
            // Servizi opzionali (fase 7), anche quelli tolti dal listino
            'servizi' => $corso->servizi()->get(),
            'piani' => PianoAbbonamento::query()
                ->where(fn (Builder $q) => $q->where('corso_id', $corso->id)->orWhereNull('corso_id'))
                ->orderByDesc('attivo')
                ->orderBy('nome')
                ->get(),
            'annoSociale' => AnnoSociale::delTenant(),
        ]);
    }

    public function edit(Corso $corso): View
    {
        $this->authorize('update', $corso);

        return view('asd.corsi.form', [
            'corso' => $corso,
            'sedi' => Sede::query()->orderBy('nome')->get(),
            'annoSociale' => AnnoSociale::delTenant(),
        ]);
    }

    public function update(CorsoRequest $request, Corso $corso): RedirectResponse
    {
        $this->authorize('update', $corso);

        $corso->update($request->validated());

        return redirect()->route('corsi.show', $corso)->with('success', 'Corso aggiornato.');
    }

    /**
     * Eliminazione (cestino): lezioni, iscrizioni e carnet restano.
     */
    public function destroy(Corso $corso): RedirectResponse
    {
        $this->authorize('delete', $corso);

        $corso->delete();

        return redirect()->route('corsi.index')->with('success', "Corso «{$corso->nome}» eliminato.");
    }

    /**
     * Lezioni settimanali dalla prima lezione all'ultima data indicata.
     */
    public function lezioni(LezioniCorsoRequest $request, Corso $corso): RedirectResponse
    {
        $this->authorize('update', $corso);
        $this->authorize('create', Evento::class);

        $lezioni = $this->corsi->creaLezioni(
            $corso,
            Carbon::parse((string) $request->validated('prima_lezione')),
            (string) $request->validated('ora_fine'),
            Carbon::parse((string) $request->validated('fino_al')),
            $request->validated('luogo'),
            $request->validated('istruttore_id'),
        );

        $n = count($lezioni);

        return redirect()->route('corsi.show', $corso)->with('success', $n === 1 ? 'Creata 1 lezione.' : "Create {$n} lezioni.");
    }

    /**
     * Istruttore di una singola lezione (sostituzione, fase 4): uno di
     * quelli assegnati al corso, o vuoto per tutti.
     */
    public function istruttoreLezione(Request $request, Corso $corso, Evento $lezione): RedirectResponse
    {
        $this->authorize('update', $corso);
        abort_unless($lezione->corso_id === $corso->id, 404);

        $validati = $request->validate([
            // Gli istruttori assegnati, più quello che la lezione ha già (anche
            // se nel frattempo è stato tolto dal corso): salvarlo non cambia nulla
            'istruttore_id' => ['nullable', 'uuid', Rule::in(array_filter([
                ...$corso->assegnazioniIstruttori()->pluck('istruttore_id')->all(),
                $lezione->istruttore_id,
            ]))],
        ], [
            'istruttore_id.in' => ParolaDocente::in('L\'istruttore scelto non è assegnato al corso.'),
        ]);

        $lezione->forceFill(['istruttore_id' => $validati['istruttore_id'] ?? null])->save();

        return redirect()->route('corsi.show', $corso)->with('success', ParolaDocente::in('Istruttore della lezione del ').$lezione->data_evento->format('d/m/Y').' aggiornato.');
    }
}
