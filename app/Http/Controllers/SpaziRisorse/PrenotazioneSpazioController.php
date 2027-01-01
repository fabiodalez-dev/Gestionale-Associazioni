<?php

namespace App\Http\Controllers\SpaziRisorse;

use App\Http\Controllers\Controller;
use App\Http\Requests\SpaziRisorse\PrenotazioneSpazioRequest;
use App\Models\PrenotazioneSpazio;
use App\Models\Spazio;
use App\Notifications\SpaziRisorse\PrenotazioneSpazioNotification;
use App\Services\SpaziRisorse\DisponibilitaSpazio;
use App\Services\SpaziRisorse\PrenotazioneSoci;
use App\Support\OraItaliana;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Prenotazioni interne degli spazi (f.8 piano "Organizzazione 3"):
 * lista + vista calendario settimanale per spazio, con rilevazione
 * conflitti di overlap (gestita nel Form Request).
 *
 * Isolamento tenant garantito dal global scope BelongsToAssociazione.
 */
class PrenotazioneSpazioController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private readonly DisponibilitaSpazio $disponibilita, private readonly PrenotazioneSoci $soci) {}

    /**
     * Lista prenotazioni + calendario settimanale dello spazio selezionato.
     *
     * Query string:
     * - spazio: id dello spazio da mostrare nel calendario (default: primo);
     * - settimana: data (Y-m-d) interna alla settimana da visualizzare.
     */
    public function index(Request $request): View
    {
        $this->authorize('viewAny', PrenotazioneSpazio::class);

        $spazi = Spazio::query()->orderBy('nome')->get();

        // Spazio selezionato per il calendario (id valido del tenant o primo)
        $spazioSelezionato = null;
        if ($request->filled('spazio')) {
            $spazioSelezionato = $spazi->firstWhere('id', $request->query('spazio'));
        }
        $spazioSelezionato ??= $spazi->first();

        // Settimana visualizzata (lunedì → domenica)
        $riferimento = $this->dataRiferimento($request->query('settimana'));
        $inizioSettimana = $riferimento->copy()->startOfWeek(Carbon::MONDAY);
        $fineSettimana = $riferimento->copy()->endOfWeek(Carbon::SUNDAY);

        // Prenotazioni della settimana per lo spazio selezionato (overlap finestra)
        $prenotazioniSettimana = collect();
        if ($spazioSelezionato !== null) {
            $prenotazioniSettimana = PrenotazioneSpazio::query()
                ->where('spazio_id', $spazioSelezionato->id)
                ->where('dal', '<', $fineSettimana)
                ->where('al', '>', $inizioSettimana)
                ->occupanti()
                ->with('richiedente')
                ->orderBy('dal')
                ->get();
        }

        // Elenco completo (prossime e in corso) per la tabella sotto il calendario
        $editPrenotazione = null;
        if ($request->filled('edit')) {
            $editPrenotazione = PrenotazioneSpazio::query()->find($request->query('edit'));
        }

        $prossime = PrenotazioneSpazio::query()
            ->with(['spazio', 'richiedente', 'socio', 'quota'])
            // Le annullate si vedono, anche passate, solo se c'è un incasso da rimborsare
            ->where(fn (Builder $q) => $q->where(fn (Builder $w) => $w->occupanti()->where('al', '>=', $this->soci->adesso()))
                ->orWhere(fn (Builder $w) => $w->where('stato', PrenotazioneSpazio::STATO_ANNULLATA)->whereHas('quota', fn (Builder $x) => $x->whereNotNull('data_pagamento'))))
            ->orderByRaw('CASE WHEN stato = ? THEN 0 ELSE 1 END', [PrenotazioneSpazio::STATO_IN_APPROVAZIONE])
            ->orderBy('dal')
            ->paginate(25)
            ->withQueryString();

        // Giorni chiusi (#36): colonne grigie nella settimana, blocco nella
        // modale per i prossimi 12 mesi, proposta della prima data libera
        $giorniChiusiSettimana = $spazioSelezionato !== null
            ? $this->disponibilita->giorniChiusi($spazioSelezionato, $inizioSettimana, $fineSettimana)
            : [];
        [$chiusurePerSede, $sedeDiSpazio] = $this->chiusureProssimiMesi($spazi);

        return view('spazi-risorse.prenotazioni.index', [
            'spazi' => $spazi,
            'spazioSelezionato' => $spazioSelezionato,
            'inizioSettimana' => $inizioSettimana,
            'fineSettimana' => $fineSettimana,
            'giorniSettimana' => $this->giorniSettimana($inizioSettimana),
            'prenotazioniPerGiorno' => $this->raggruppaPerGiorno($prenotazioniSettimana),
            'prossime' => $prossime,
            'editPrenotazione' => $editPrenotazione,
            'giorniChiusiSettimana' => $giorniChiusiSettimana,
            'chiusurePerSede' => $chiusurePerSede,
            'sedeDiSpazio' => $sedeDiSpazio,
            'proposta' => $this->proposta($spazioSelezionato),
        ]);
    }

    /**
     * Giorni chiusi dei prossimi 12 mesi per ogni sede degli spazi (una
     * lettura per sede) e la sede di ogni spazio, per la modale.
     *
     * @param  Collection<int, Spazio>  $spazi
     * @return array{0: array<string, array<string, string>>, 1: array<string, string>}
     */
    private function chiusureProssimiMesi(Collection $spazi): array
    {
        $da = OraItaliana::giorno();
        $a = $da->copy()->addMonths(12);
        $perSede = [];
        $sedeDiSpazio = [];

        foreach ($spazi as $spazio) {
            $chiave = $spazio->associazione_id.'|'.($spazio->sede_id ?? '');
            $perSede[$chiave] ??= $this->disponibilita->giorniChiusi($spazio, $da, $a);
            $sedeDiSpazio[$spazio->id] = $chiave;
        }

        return [$perSede, $sedeDiSpazio];
    }

    /**
     * Prima fascia libera proposta per "Nuova prenotazione": un'ora dalle
     * 9 di domani, o del primo giorno aperto e libero dopo.
     *
     * @return array{dal: string, al: string}|null
     */
    private function proposta(?Spazio $spazio): ?array
    {
        if ($spazio === null) {
            return null;
        }

        $dal = OraItaliana::giorno()->addDay()->setTime(9, 0);
        $prima = $this->disponibilita->primaDataDisponibile($spazio, $dal, $dal->copy()->addHour());

        return $prima === null ? null : [
            'dal' => $prima->format('Y-m-d\TH:i'),
            'al' => $prima->addHour()->format('Y-m-d\TH:i'),
        ];
    }

    public function store(PrenotazioneSpazioRequest $request): RedirectResponse
    {
        $this->authorize('create', PrenotazioneSpazio::class);

        $spazioId = (string) $request->validated('spazio_id');
        $dal = $request->date('dal');
        $al = $request->date('al');

        // Ricontrollo dell'overlap DENTRO la transazione con lock applicativo
        // sulla riga spazio: serializza le richieste concorrenti per lo stesso
        // spazio così che due prenotazioni sovrapposte non passino entrambe
        // (la validazione del Form Request è solo un check-then-act non atomico).
        DB::transaction(function () use ($request, $spazioId, $dal, $al): void {
            $this->lockSpazio($spazioId);
            $this->assertNessunConflitto($spazioId, $dal, $al);

            PrenotazioneSpazio::create([
                'spazio_id' => $spazioId,
                'titolo' => $request->validated('titolo'),
                'dal' => $dal,
                'al' => $al,
                'note' => $request->validated('note'),
                'richiedente_id' => $request->user()?->id,
            ]);
        });

        return redirect()
            ->route('spazi.prenotazioni.index', ['spazio' => $spazioId])
            ->with('success', 'Prenotazione registrata con successo.');
    }

    public function update(PrenotazioneSpazioRequest $request, PrenotazioneSpazio $prenotazione): RedirectResponse
    {
        $this->authorize('update', $prenotazione);

        $validated = $request->validated();
        $spazioId = (string) $validated['spazio_id'];
        $dal = $request->date('dal');
        $al = $request->date('al');

        // Stesso ricontrollo atomico dello store, escludendo la prenotazione
        // corrente dal confronto (un edit non va in conflitto con sé stessa).
        DB::transaction(function () use ($prenotazione, $validated, $spazioId, $dal, $al): void {
            $this->lockSpazio($spazioId);
            if (in_array($prenotazione->refresh()->stato, PrenotazioneSpazio::CHIUSI, true)) {
                throw ValidationException::withMessages(['dal' => 'La prenotazione è annullata: non si può modificare.']);
            }
            $this->assertNessunConflitto($spazioId, $dal, $al, $prenotazione->id);

            $prenotazione->update($validated);
        });
        if ($prenotazione->socio_id !== null && $prenotazione->wasChanged(['dal', 'al', 'spazio_id'])) {
            DB::transaction(fn () => $this->soci->spostata($prenotazione));
            $this->soci->avvisa($prenotazione, PrenotazioneSpazioNotification::ESITO_SPOSTATA);
        }

        return redirect()
            ->route('spazi.prenotazioni.index', ['spazio' => $prenotazione->spazio_id])
            ->with('success', 'Prenotazione aggiornata con successo.');
    }

    /**
     * Lock applicativo sulla riga spazio (mutex per-spazio). Su sqlite (test)
     * lockForUpdate è un no-op, ma la transazione serializza comunque le
     * scritture; su MySQL (produzione) il lock impedisce la race di overlap.
     */
    private function lockSpazio(string $spazioId): void
    {
        // Su sqlite (test) lockForUpdate è un no-op: la riga viene comunque
        // riletta come punto di sincronizzazione esplicito della transazione.
        Spazio::query()
            ->whereKey($spazioId)
            ->when(
                DB::connection()->getDriverName() !== 'sqlite',
                fn ($q) => $q->lockForUpdate()
            )
            ->first();
    }

    /**
     * Rilancia l'errore di conflitto overlap (stesso messaggio del Form
     * Request) se un'altra prenotazione si sovrappone all'intervallo: usato
     * DENTRO la transazione, dopo il lock, come barriera anti-race.
     *
     * @throws ValidationException
     */
    private function assertNessunConflitto(
        string $spazioId,
        ?Carbon $dal,
        ?Carbon $al,
        ?string $ignoraId = null
    ): void {
        if ($dal === null || $al === null) {
            return;
        }

        $conflitto = PrenotazioneSpazio::query()
            ->inConflittoCon($spazioId, $dal, $al, $ignoraId)
            ->orderBy('dal')
            ->first();

        if ($conflitto !== null) {
            throw ValidationException::withMessages([
                'dal' => sprintf(
                    'Lo spazio è già prenotato per "%s" dal %s al %s. Scegli un altro orario.',
                    $conflitto->titolo,
                    $conflitto->dal->format('d/m/Y H:i'),
                    $conflitto->al->format('d/m/Y H:i'),
                ),
            ]);
        }
    }

    public function destroy(PrenotazioneSpazio $prenotazione): RedirectResponse
    {
        $this->authorize('delete', $prenotazione);

        $spazioId = $prenotazione->spazio_id;
        // Quella futura di un socio si annulla: riceve l'email e la quota non pagata si toglie
        if ($prenotazione->socio_id !== null && $prenotazione->dal->gt($this->soci->adesso())
            && $this->soci->annulla($prenotazione, PrenotazioneSpazio::STATO_ANNULLATA)) {
            return redirect()
                ->route('spazi.prenotazioni.index', ['spazio' => $spazioId])
                ->with('success', 'Prenotazione annullata: il socio riceve un\'email.');
        }
        $prenotazione->delete();

        return redirect()
            ->route('spazi.prenotazioni.index', ['spazio' => $spazioId])
            ->with('success', 'Prenotazione eliminata con successo.');
    }

    /** Il rimborso si fa a mano: qui si segna che è fatto, e la riga esce dall'elenco. */
    public function rimborsata(PrenotazioneSpazio $prenotazione): RedirectResponse
    {
        $this->authorize('update', $prenotazione);
        $fatto = $prenotazione->daRimborsare() && $prenotazione->update(['stato' => PrenotazioneSpazio::STATO_RIMBORSATA]);

        return redirect()
            ->route('spazi.prenotazioni.index', ['spazio' => $prenotazione->spazio_id])
            ->with($fatto ? 'success' : 'error', $fatto ? 'Rimborso segnato come fatto.' : 'Questa prenotazione non è da rimborsare.');
    }

    /** Risposta alla richiesta di un socio. */
    public function valuta(Request $request, PrenotazioneSpazio $prenotazione): RedirectResponse
    {
        $this->authorize('update', $prenotazione);
        $accetta = $request->validate(['esito' => ['required', 'in:approva,rifiuta']])['esito'] === 'approva';

        $fatto = $prenotazione->stato === PrenotazioneSpazio::STATO_IN_APPROVAZIONE
            && ($accetta ? $this->soci->approva($prenotazione) : $this->soci->annulla($prenotazione, PrenotazioneSpazioNotification::ESITO_RIFIUTATA));

        return redirect()
            ->route('spazi.prenotazioni.index', ['spazio' => $prenotazione->spazio_id])
            ->with($fatto ? 'success' : 'error', match (true) {
                ! $fatto => 'La richiesta è già stata valutata.',
                $accetta => 'Richiesta approvata: il socio riceve un\'email.',
                default => 'Richiesta rifiutata: il socio riceve un\'email.',
            });
    }

    /**
     * Data interna alla settimana da visualizzare (oggi se assente/invalida).
     */
    private function dataRiferimento(mixed $settimana): Carbon
    {
        if (is_string($settimana) && $settimana !== '') {
            try {
                return Carbon::parse($settimana);
            } catch (\Throwable) {
                // valore non valido → oggi
            }
        }

        return OraItaliana::giorno();
    }

    /**
     * I 7 giorni della settimana (lunedì → domenica).
     *
     * @return list<Carbon>
     */
    private function giorniSettimana(Carbon $inizioSettimana): array
    {
        $giorni = [];
        for ($i = 0; $i < 7; $i++) {
            $giorni[] = $inizioSettimana->copy()->addDays($i);
        }

        return $giorni;
    }

    /**
     * Raggruppa le prenotazioni per giorno (chiave Y-m-d) per il calendario.
     *
     * @param  Collection<int, PrenotazioneSpazio>  $prenotazioni
     * @return Collection<string, Collection<int, PrenotazioneSpazio>>
     */
    private function raggruppaPerGiorno(Collection $prenotazioni): Collection
    {
        return $prenotazioni->groupBy(fn (PrenotazioneSpazio $p) => $p->dal->format('Y-m-d'));
    }
}
