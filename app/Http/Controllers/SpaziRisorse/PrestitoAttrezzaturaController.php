<?php

namespace App\Http\Controllers\SpaziRisorse;

use App\Http\Controllers\Concerns\AvvisaGiornoChiuso;
use App\Http\Controllers\Controller;
use App\Http\Requests\SpaziRisorse\PrestitoAttrezzaturaRequest;
use App\Http\Requests\SpaziRisorse\ProrogaPrestitoRequest;
use App\Models\Attrezzatura;
use App\Models\PrestitoAttrezzatura;
use App\Models\Socio;
use App\Services\Calendario\CalendarioAperture;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Prestiti delle attrezzature ai soci (f.10 piano "Organizzazione 3"):
 * registrazione con disponibilità calcolata e blocco se non disponibile
 * (Form Request), azione "registra restituzione", storico per socio.
 *
 * Isolamento tenant garantito dal global scope BelongsToAssociazione.
 */
class PrestitoAttrezzaturaController extends Controller
{
    use AuthorizesRequests;
    use AvvisaGiornoChiuso;

    public const BENE_FERMO = 'Questo bene è fuori uso: non si presta finché non torna in funzione.';

    public function __construct(private readonly CalendarioAperture $calendario) {}

    /**
     * Elenco prestiti con filtro stato (attivi / in ritardo / restituiti)
     * e form di nuovo prestito.
     */
    public function index(Request $request): View
    {
        $this->authorize('viewAny', PrestitoAttrezzatura::class);

        $filtro = (string) $request->query('filtro', 'attivi');
        $filtro = in_array($filtro, ['attivi', 'ritardo', 'restituiti', 'tutti'], true) ? $filtro : 'attivi';

        $prestiti = PrestitoAttrezzatura::query()
            ->with(['attrezzatura', 'socio'])
            ->when($filtro === 'attivi', fn ($q) => $q->attivi())
            ->when($filtro === 'ritardo', fn ($q) => $q->inRitardo())
            ->when($filtro === 'restituiti', fn ($q) => $q->whereNotNull('restituito_at'))
            ->orderByDesc('dal')
            ->paginate(25)
            ->withQueryString();

        // Attrezzature con disponibilità calcolata per il select del form
        // (senza quelle perse, fuori circolazione)
        $attrezzature = Attrezzatura::query()
            ->withExists('viaggioAperto as in_viaggio')
            ->where('stato', '!=', Attrezzatura::STATO_PERSO)
            ->withSum(['prestiti as quantita_in_prestito' => fn ($q) => $q->whereNull('restituito_at')], 'quantita')
            ->orderBy('nome')
            ->get();

        return view('spazi-risorse.prestiti.index', [
            'prestiti' => $prestiti,
            'attrezzature' => $attrezzature,
            'soci' => Socio::query()->where('stato', '!=', Socio::STATO_NON_AMMESSO)->orderBy('cognome')->orderBy('nome')->get(),
            'filtro' => $filtro,
            // Restituzione proposta: tra una settimana, o il primo giorno aperto dopo (#37)
            'restituzioneProposta' => $this->calendario->primoGiornoAperto(now()->addWeek()->startOfDay())->toDateString(),
        ]);
    }

    public function store(PrestitoAttrezzaturaRequest $request): RedirectResponse
    {
        $this->authorize('create', PrestitoAttrezzatura::class);

        $validated = $request->validated();
        $attrezzaturaId = (string) $validated['attrezzatura_id'];
        $richiesta = (int) $validated['quantita'];

        // Ricontrollo della disponibilità DENTRO la transazione con lock
        // applicativo sulla riga attrezzatura: serializza i prestiti concorrenti
        // sulla stessa attrezzatura, così che la somma dei pezzi in prestito non
        // superi la quantità totale (la validazione del Form Request è un
        // check-then-act non atomico aggirabile sotto concorrenza).
        DB::transaction(function () use ($validated, $attrezzaturaId, $richiesta): void {
            $attrezzatura = $this->lockAttrezzatura($attrezzaturaId);

            if ($attrezzatura === null) {
                return; // già coperto da exists nel Form Request
            }

            // Può essere stato fermato mentre il modulo era aperto
            if ($attrezzatura->fermo()) {
                throw ValidationException::withMessages(['attrezzatura_id' => self::BENE_FERMO]);
            }

            $disponibile = $attrezzatura->quantitaDisponibile();

            if ($richiesta > $disponibile) {
                throw ValidationException::withMessages([
                    'quantita' => sprintf(
                        'Disponibilità insufficiente: richiesti %d pezzi ma solo %d disponibili (su %d totali).',
                        $richiesta,
                        $disponibile,
                        (int) $attrezzatura->quantita,
                    ),
                ]);
            }

            PrestitoAttrezzatura::create($validated);
        });

        // Data scelta a mano: resta com'è, con un avviso se il giorno è chiuso
        // per la sede dello spazio dell'attrezzatura (stessa regola di #35)
        $prestito = new PrestitoAttrezzatura(['attrezzatura_id' => $attrezzaturaId]);

        return $this->avvisaSeGiornoChiuso(
            redirect()->route('prestiti.index')->with('success', 'Prestito registrato con successo.'),
            $request->date('restituzione_prevista'),
            $prestito->sedeId(),
            PrestitoAttrezzatura::currentAssociazioneId(),
        );
    }

    /**
     * Proroga (#37): la nuova restituzione prevista slitta al primo giorno
     * in cui la sede dello spazio dell'attrezzatura è aperta.
     */
    public function proroga(ProrogaPrestitoRequest $request, PrestitoAttrezzatura $prestito): RedirectResponse
    {
        $this->authorize('update', $prestito);

        if (! $prestito->isAttivo()) {
            return redirect()->back()->with('warning', 'Il prestito è già stato restituito: non si può prorogare.');
        }

        $precedente = $prestito->restituzione_prevista->toDateString();
        $richiesta = $request->date('nuova_data');
        $nuova = $this->calendario->primoGiornoAperto($richiesta, $prestito->sedeId(), $prestito->associazione_id);

        $prestito->update(['restituzione_prevista' => $nuova->toDateString()]);

        activity()
            ->performedOn($prestito)
            ->causedBy($request->user())
            ->withProperties(['da' => $precedente, 'a' => $nuova->toDateString(), 'richiesta' => $richiesta->toDateString()])
            ->event('proroga')
            ->log('Proroga del prestito');

        $messaggio = $nuova->isSameDay($richiesta)
            ? sprintf('Prestito prorogato al %s.', $nuova->format('d/m/Y'))
            : sprintf('Il %s è chiuso: prestito prorogato al primo giorno aperto, %s.', $richiesta->format('d/m/Y'), $nuova->format('d/m/Y'));

        return redirect()->back()->with('success', $messaggio);
    }

    /**
     * Lock applicativo sulla riga attrezzatura (mutex per-attrezzatura). Su
     * sqlite (test) lockForUpdate è un no-op ma la transazione serializza
     * comunque; su MySQL (produzione) il lock chiude la race sui prestiti.
     */
    private function lockAttrezzatura(string $attrezzaturaId): ?Attrezzatura
    {
        return Attrezzatura::query()
            ->whereKey($attrezzaturaId)
            ->when(
                DB::connection()->getDriverName() !== 'sqlite',
                fn ($q) => $q->lockForUpdate()
            )
            ->first();
    }

    /**
     * Registra la restituzione: imposta restituito_at = ora, riaprendo la
     * disponibilità dell'attrezzatura. Idempotente (no-op se già restituito).
     */
    public function restituisci(PrestitoAttrezzatura $prestito): RedirectResponse
    {
        $this->authorize('update', $prestito);

        if ($prestito->isAttivo()) {
            $prestito->update(['restituito_at' => now()]);
        }

        return redirect()
            ->back()
            ->with('success', 'Restituzione registrata con successo.');
    }

    public function destroy(PrestitoAttrezzatura $prestito): RedirectResponse
    {
        $this->authorize('delete', $prestito);

        $prestito->delete();

        return redirect()
            ->route('prestiti.index')
            ->with('success', 'Prestito eliminato con successo.');
    }
}
