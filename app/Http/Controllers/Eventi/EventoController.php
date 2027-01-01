<?php

namespace App\Http\Controllers\Eventi;

use App\Http\Controllers\Controller;
use App\Http\Requests\Eventi\EventoRequest;
use App\Models\Associazione;
use App\Models\Evento;
use App\Plugin\Agganci;
use App\Services\ApiV1\AzioniEsterne;
use App\Services\Eventi\CopertinaEvento;
use App\Services\Prenotazioni\CapienzaEventoService;
use App\Services\Prenotazioni\PrenotazioneService;
use App\Services\SpaziRisorse\ConflittoSpazioEvento;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * CRUD eventi dell'associazione (pagina admin "eventi" del legacy).
 *
 * Isolamento tenant: il global scope BelongsToAssociazione filtra lettura,
 * binding e scrittura; un id di un altro tenant produce 404
 * (equivalente Laravel del "redirect silenzioso" legacy).
 */
class EventoController extends Controller
{
    use AuthorizesRequests;

    /**
     * Lista eventi con ricerca testuale, contatore tessere create
     * ed eventuale evento in modifica (?edit=...).
     */
    public function index(Request $request): View
    {
        $this->authorize('viewAny', Evento::class);

        $search = trim((string) $request->query('search', ''));
        // Lezioni dei corsi (modalità ASD/SSD, issue #83): nascoste finché
        // non si chiede di vederle, altrimenti riempirebbero l'elenco
        $conLezioni = $request->boolean('lezioni');

        $eventi = Evento::query()
            ->withCount('tessereCreate')
            ->when(! $conLezioni, fn ($query) => $query->whereNull('corso_id'))
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($q) use ($search) {
                    $q->where('titolo', 'like', "%{$search}%")
                        ->orWhere('descrizione', 'like', "%{$search}%")
                        ->orWhere('luogo', 'like', "%{$search}%");
                });
            })
            ->orderByDesc('data_evento')
            ->paginate(25)
            ->withQueryString();

        // ?edit={id}: form precompilato; id altrui/inesistente → nessun errore (parità legacy)
        $editEvento = null;
        if ($request->filled('edit')) {
            $editEvento = Evento::query()->find($request->query('edit'));
        }
        // Il modulo serve a creare e a modificare: si mostra a chi può inviarlo
        if ($editEvento !== null && Gate::denies('update', $editEvento)) {
            $editEvento = null;
        }
        $conModulo = $editEvento !== null || Gate::allows('create', Evento::class);

        // Associazione corrente: serve per il link "anteprima pubblica"
        // /a/{slug}/eventi/{id} (mostrato solo se lo slug esiste)
        $associazioneCorrente = Associazione::query()->find(Evento::currentAssociazioneId());
        // Il filtro compare solo se ci sono lezioni da mostrare o nascondere
        $haLezioni = $conLezioni || Evento::query()->whereNotNull('corso_id')->exists();

        return view('eventi.index', [
            'eventi' => $eventi,
            'editEvento' => $editEvento,
            'conModulo' => $conModulo,
            'search' => $search,
            'conLezioni' => $conLezioni,
            'haLezioni' => $haLezioni,
            'slugAssociazione' => $associazioneCorrente?->slug,
            'azioniEsterne' => app(AzioniEsterne::class)->disponibili('evento'),
            'azioniPlugin' => app(Agganci::class)->perOgni(Agganci::EVENTO, collect($eventi->items())->mapWithKeys(fn (Evento $e): array => [$e->id => ['evento' => $e->id]])->all()),
            'frontendAttivo' => (bool) ($associazioneCorrente?->frontend_pubblico_attivo),
        ]);
    }

    public function store(EventoRequest $request, CopertinaEvento $copertine): RedirectResponse
    {
        $this->authorize('create', Evento::class);

        $evento = Evento::create($request->senzaCopertina());
        $copertine->daModulo($request, [$evento]);

        return $this->conConflittiSpazio(
            redirect()->route('eventi.index')->with('success', 'Evento creato con successo.'),
            $evento
        );
    }

    /**
     * Modifica dell'evento sotto il mutex per-evento: la capienza viene
     * ricontrollata sui posti occupati correnti (issue #22).
     */
    public function update(EventoRequest $request, Evento $evento, CapienzaEventoService $capienza, CopertinaEvento $copertine): RedirectResponse
    {
        $this->authorize('update', $evento);

        // Salvataggio sotto il mutex per-evento: la capienza viene
        // ricontrollata sui posti occupati correnti (la FormRequest è solo il
        // primo controllo); se scende sotto → errore di validazione su capienza
        $evento = $capienza->aggiornaEvento($evento, $request->senzaCopertina());
        $copertine->daModulo($request, [$evento]);

        return $this->conConflittiSpazio(
            redirect()->route('eventi.index')->with('success', 'Evento aggiornato con successo.'),
            $evento->refresh()
        );
    }

    /**
     * f.11 piano "Organizzazione 3": se l'evento ha uno spazio assegnato e
     * questo è in conflitto con prenotazioni interne o altri eventi nello
     * stesso orario, allega un WARNING NON bloccante al redirect (l'evento è
     * già stato salvato). Senza spazio o senza conflitti, redirect invariato.
     */
    private function conConflittiSpazio(RedirectResponse $redirect, Evento $evento): RedirectResponse
    {
        $conflitti = app(ConflittoSpazioEvento::class)->perEvento($evento);

        if ($conflitti === []) {
            return $redirect;
        }

        return $redirect->with(
            'warning',
            'Attenzione: lo spazio scelto risulta già occupato. Conflitti: '
            .implode('; ', $conflitti).'.'
        );
    }

    /**
     * Eliminazione evento: i partecipanti vengono rimossi (cascade),
     * le tessere emesse durante l'evento restano (riferimento storico).
     * Le prenotazioni aperte di un evento non ancora svolto vengono
     * annullate con notifica (il biglietto non resta valido).
     */
    public function destroy(Evento $evento, PrenotazioneService $prenotazioni): RedirectResponse
    {
        $this->authorize('delete', $evento);

        // Annullamento prenotazioni e soft delete in un'unica transazione
        $prenotazioni->eliminaEvento($evento);

        return redirect()
            ->route('eventi.index')
            ->with('success', 'Evento eliminato con successo.');
    }
}
