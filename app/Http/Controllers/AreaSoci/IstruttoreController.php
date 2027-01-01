<?php

namespace App\Http\Controllers\AreaSoci;

use App\Http\Controllers\Controller;
use App\Models\Evento;
use App\Models\Istruttore;
use App\Models\MovimentoIngresso;
use App\Models\PropostaOre;
use App\Models\Socio;
use App\Services\Asd\AreaIstruttore;
use App\Services\Asd\OreIstruttoriService;
use App\Services\Asd\SchedeMinori;
use App\Support\OraItaliana;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * «I miei corsi» in area soci, per il socio che insegna: lezioni, appello dal
 * telefono e ore. A chi non insegna le pagine rispondono 404.
 */
class IstruttoreController extends Controller
{
    public function __construct(private readonly AreaIstruttore $area, private readonly SchedeMinori $schede) {}

    public function index(Request $request): View
    {
        $istruttore = $this->istruttore($request);

        return view('area-soci.istruttore.index', [
            'lezioni' => $this->area->calendario($istruttore)->groupBy(fn (Evento $l) => match (true) {
                $l->data_evento->isSameDay(OraItaliana::adesso()) => 'oggi',
                $l->data_evento->lt(OraItaliana::adesso()) => 'passate',
                default => 'prossime',
            }),
            'corsi' => $istruttore->assegnazioni()->with('corso:id,nome')->get()->pluck('corso')->filter(),
            'giorniAppello' => AreaIstruttore::GIORNI_APPELLO,
        ] + $this->area->riepilogoOre($istruttore));
    }

    public function show(Request $request, Evento $lezione): View
    {
        $istruttore = $this->conLezione($request, $lezione);
        $soci = $this->area->elenco($lezione);

        // Nel registro resta chi ha aperto un elenco con dei minori, una volta al giorno
        if ($soci->contains(fn (Socio $s) => $s->isMinorenne()) && cache()->add("appello:{$istruttore->id}:{$lezione->id}", true, OraItaliana::mezzanotte()->addDay())) {
            activity('accessi')->causedBy($request->user('socio'))->performedOn($lezione)->event('consultato')->log('Elenco della lezione con soci minorenni aperto dall\'area soci');
        }

        $presenti = $this->area->presenti($lezione)->pluck('socio_id');
        $daScalare = $this->area->daScalare($lezione, $soci->whereIn('id', $presenti))->pluck('id');

        return view('area-soci.istruttore.lezione', [
            'lezione' => $lezione,
            'soci' => $soci,
            'presenti' => $presenti->diff($daScalare)->flip(),
            'daScalare' => $daScalare->flip(),
            'avvisi' => $soci->mapWithKeys(fn (Socio $s) => [$s->id => $this->area->avvisi($s, $lezione)]),
            'aperto' => $this->area->appelloAperto($lezione),
            'schedeMinori' => $this->schedeAperte($istruttore, $lezione),
        ]);
    }

    public function appello(Request $request, Evento $lezione): RedirectResponse
    {
        $this->conLezione($request, $lezione);
        $dati = $request->validate(['presenti' => ['array', 'max:500'], 'presenti.*' => ['uuid']]);
        $esito = $this->area->appello($lezione, array_values($dati['presenti'] ?? []));

        return redirect()->route('area-soci.lezioni.show', $lezione)
            ->with('success', match ($esito['nuove']) {
                0 => 'Nessuna nuova presenza.',
                1 => 'Segnata 1 presenza.',
                default => "Segnate {$esito['nuove']} presenze.",
            })
            ->with('rifiuti', $esito['rifiuti']);
    }

    public function foto(Request $request, Evento $lezione, string $socio): BinaryFileResponse
    {
        $this->conLezione($request, $lezione);
        $percorso = $this->area->elenco($lezione)->firstWhere('id', $socio)?->fotoPercorso();
        abort_if($percorso === null, 404);

        return response()->file($percorso, ['Cache-Control' => 'private, max-age=300']);
    }

    public function minore(Request $request, Evento $lezione, string $socio): View
    {
        $minore = $this->iscrittoMinore($request, $lezione, $socio);
        $scheda = $this->schede->scheda($minore);
        if ($scheda !== null) {
            /** @var Socio $chi */
            $chi = $request->user('socio');
            $this->schede->annotaAccesso($minore, $chi);
        }
        $ultimo = $this->schede->movimenti($minore)->first();

        return view('area-soci.istruttore.minore', [
            'lezione' => $lezione,
            'socio' => $minore,
            'scheda' => $scheda,
            'daRinnovare' => $scheda !== null && $this->schede->daRinnovare($scheda),
            'ritiro' => $this->schede->ritiro($minore, $scheda),
            'dentro' => $ultimo?->tipo === MovimentoIngresso::ENTRATA && $ultimo->registrato_il?->gte(OraItaliana::mezzanotte()),
        ]);
    }

    public function movimento(Request $request, Evento $lezione, string $socio): RedirectResponse
    {
        $minore = $this->iscrittoMinore($request, $lezione, $socio);
        abort_unless($lezione->data_evento->isSameDay(OraItaliana::adesso()), 404);
        /** @var Socio $chi */
        $chi = $request->user('socio');
        $this->schede->registra($request, $minore, $chi->nome_completo, $lezione);

        return redirect()->route('area-soci.lezioni.show', $lezione)->with('success', 'Registrato.');
    }

    /** Le schede si aprono solo a chi è autorizzato, dal giorno prima al giorno dopo la lezione. */
    private function schedeAperte(Istruttore $istruttore, Evento $lezione): bool
    {
        return $istruttore->vede_schede_minori && $this->schede->attive($lezione->associazione) && $lezione->data_evento->betweenIncluded(OraItaliana::adesso()->subDay()->startOfDay(), OraItaliana::adesso()->addDay()->endOfDay());
    }

    private function iscrittoMinore(Request $request, Evento $lezione, string $socio): Socio
    {
        $istruttore = $this->conLezione($request, $lezione);
        $minore = $this->area->elenco($lezione)->firstWhere('id', $socio);
        abort_unless($minore instanceof Socio && $minore->isMinorenne() && $this->schedeAperte($istruttore, $lezione), 404);

        return $minore;
    }

    public function proponi(Request $request, OreIstruttoriService $ore): RedirectResponse
    {
        $istruttore = $this->istruttore($request);
        $dati = $request->validate([
            'data' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.OraItaliana::oggi()->toDateString(), 'after:-1 year'],
            'ore' => ['required', 'numeric', 'decimal:0,2', 'min:0.25', 'max:24'],
            'corso_id' => ['nullable', Rule::in($ore->corsiAssegnati($istruttore))],
            'note' => ['required', 'string', 'max:500'],
        ], attributes: ['corso_id' => 'corso', 'note' => 'attività']);

        PropostaOre::query()->create($dati + ['associazione_id' => $istruttore->associazione_id, 'istruttore_id' => $istruttore->id]);

        return redirect()->route('area-soci.lezioni')->with('success', 'Ore inviate alla segreteria.');
    }

    private function istruttore(Request $request): Istruttore
    {
        /** @var Socio $socio */
        $socio = $request->user('socio');

        return $this->area->istruttore($socio) ?? abort(404);
    }

    private function conLezione(Request $request, Evento $lezione): Istruttore
    {
        $istruttore = $this->istruttore($request);
        abort_unless($this->area->vede($istruttore, $lezione), 404);

        return $istruttore;
    }
}
