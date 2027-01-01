<?php

namespace App\Http\Controllers\Soci;

use App\Http\Controllers\Controller;
use App\Models\ArticoloMateriale;
use App\Models\ConsegnaMateriale;
use App\Services\Soci\DestinatariSoci;
use App\Support\OraItaliana;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Divise e materiale: taglie, consegne, resi e pezzi da ordinare.
 */
class MaterialeController extends Controller
{
    use AuthorizesRequests;

    public function index(): View
    {
        $this->authorize('viewAny', ArticoloMateriale::class);

        return view('soci.materiale.index', ['articoli' => ArticoloMateriale::query()->with('consegne')->orderBy('archiviato')->orderBy('nome')->get()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', ArticoloMateriale::class);

        return redirect()->route('materiale.show', ArticoloMateriale::create($this->valida($request)))->with('success', 'Articolo aggiunto.');
    }

    public function show(ArticoloMateriale $articolo): View
    {
        $this->authorize('view', $articolo);

        return view('soci.materiale.show', [
            'articolo' => $articolo->load('consegne'),
            'consegne' => $articolo->consegne()->with('socio')->orderByRaw('consegnato_il is not null')->orderByRaw('reso_il is not null')->orderByDesc('created_at')->paginate(50),
        ]);
    }

    public function update(Request $request, ArticoloMateriale $articolo): RedirectResponse
    {
        $this->authorize('update', $articolo);

        $articolo->update($this->valida($request) + ['archiviato' => $request->boolean('archiviato')]);

        return redirect()->route('materiale.show', $articolo)->with('success', 'Articolo salvato.');
    }

    public function destroy(ArticoloMateriale $articolo): RedirectResponse
    {
        $this->authorize('delete', $articolo);
        if ($articolo->consegne()->exists()) {
            return back()->with('error', 'Ha già delle assegnazioni: archivialo.');
        }
        $articolo->delete();

        return redirect()->route('materiale.index')->with('success', 'Articolo eliminato.');
    }

    /** Prenota l'articolo per più soci: la taglia la sceglie la segreteria o il socio. */
    public function assegna(Request $request, ArticoloMateriale $articolo, DestinatariSoci $destinatari): RedirectResponse
    {
        $this->authorize('update', $articolo);

        $dati = $request->validate([
            'taglia' => ['nullable', Rule::in($articolo->nomiTaglie())],
            'quantita' => ['required', 'integer', 'min:1', 'max:100'],
        ], [], ['quantita' => 'quantità']);
        $soci = $destinatari->scelti($request);
        // Chi ce l'ha già in lista non la riceve due volte
        $presenti = $articolo->consegne()->whereNull('reso_il')->pluck('socio_id')->all();
        $nuovi = $soci->reject(fn ($s) => in_array($s->id, $presenti, true));
        DB::transaction(fn () => $nuovi->each(fn ($s) => $articolo->consegne()->create($dati + ['associazione_id' => $articolo->associazione_id, 'socio_id' => $s->id])));

        return redirect()->route('materiale.show', $articolo)->with('success', 'Assegnato a '.$nuovi->count().' soci'.($nuovi->count() < $soci->count() ? '; '.($soci->count() - $nuovi->count()).' lo avevano già.' : '.'));
    }

    public function consegna(Request $request, ArticoloMateriale $articolo, ConsegnaMateriale $consegna): RedirectResponse
    {
        $this->authorize('update', $articolo);
        abort_unless($consegna->articolo_id === $articolo->id, 404);

        $dati = $request->validate([
            'taglia' => ['nullable', Rule::in($articolo->nomiTaglie())],
            'consegnato_il' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.OraItaliana::oggi()->toDateString()],
            'reso_il' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.OraItaliana::oggi()->toDateString(), 'after_or_equal:consegnato_il'],
            'note' => ['nullable', 'string', 'max:255'],
        ], [], ['consegnato_il' => 'data di consegna', 'reso_il' => 'data del reso']);
        if (isset($dati['consegnato_il']) && ! isset($dati['taglia']) && $articolo->nomiTaglie() !== []) {
            throw ValidationException::withMessages(['taglia' => 'Scegli la taglia prima della consegna.']);
        }
        if (isset($dati['reso_il']) && ! isset($dati['consegnato_il'])) {
            throw ValidationException::withMessages(['reso_il' => 'Scrivi prima la data di consegna.']);
        }
        $consegna->update($dati + ['taglia' => null, 'consegnato_il' => null, 'reso_il' => null, 'note' => null]);

        return redirect()->route('materiale.show', $articolo)->with('success', 'Consegna aggiornata.');
    }

    public function togli(ArticoloMateriale $articolo, ConsegnaMateriale $consegna): RedirectResponse
    {
        $this->authorize('update', $articolo);
        abort_unless($consegna->articolo_id === $articolo->id && $consegna->consegnato_il === null, 404);

        $consegna->delete();

        return redirect()->route('materiale.show', $articolo)->with('success', 'Assegnazione tolta.');
    }

    /**
     * Le taglie si scrivono come "S 10, M 20, L"; senza taglie basta il numero.
     *
     * @return array<string, mixed>
     */
    private function valida(Request $request): array
    {
        $dati = $request->validate(['nome' => ['required', 'string', 'max:150'], 'taglie' => ['nullable', 'string', 'max:1000']]);
        $taglie = [];
        foreach (array_filter(array_map(trim(...), explode(',', $dati['taglie'] ?? ''))) as $voce) {
            // "44 10": taglia 44, dieci pezzi. Un numero solo è la quantità senza taglie
            if (! preg_match('/^(?:(?<taglia>\S{1,20})(?:\s+(?<pezzi>\d{1,5}))?)$/u', $voce, $m)) {
                throw ValidationException::withMessages(['taglie' => 'Non capisco "'.$voce.'": scrivi taglia e pezzi, per esempio "M 20".']);
            }
            $taglie[$m['taglia']] = (int) ($m['pezzi'] ?? 0);
        }
        if (count($taglie) === 1 && ctype_digit((string) array_key_first($taglie)) && reset($taglie) === 0) {
            $taglie = ['' => (int) array_key_first($taglie)];
        }

        return ['nome' => $dati['nome'], 'taglie' => $taglie === [] ? null : $taglie, 'da_restituire' => $request->boolean('da_restituire')];
    }
}
