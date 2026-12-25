<?php

namespace App\Http\Controllers\Soci;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\ModelloEsportazione;
use App\Models\Utente;
use App\Services\Soci\CampiEsportazione;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Modelli di esportazione: colonne, ordine, intestazioni e formato scelti una volta. */
class ModelloEsportazioneController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private readonly CampiEsportazione $campi) {}

    public function index(Request $request): View
    {
        $this->authorize('viewAny', ModelloEsportazione::class);
        $modelli = ModelloEsportazione::query()->visibiliA($this->utente($request))->orderBy('nome')->get();
        $associazione = $this->associazione();

        return view('soci.modelli-esportazione.index', [
            'modelli' => $modelli,
            'senzaDato' => $modelli->mapWithKeys(fn (ModelloEsportazione $m): array => [$m->id => $this->campi->senzaDato($m, $associazione)]),
        ]);
    }

    public function create(Request $request): View
    {
        $this->authorize('create', ModelloEsportazione::class);

        return $this->modulo($request, new ModelloEsportazione([
            'user_id' => $this->utente($request)->id, 'formato' => 'xlsx', 'separatore' => ';', 'formato_data' => 'd/m/Y', 'con_intestazioni' => true,
            'colonne' => [
                ['campo' => 'cognome', 'intestazione' => 'Cognome', 'valore' => null],
                ['campo' => 'nome', 'intestazione' => 'Nome', 'valore' => null],
                ['campo' => 'codice_fiscale', 'intestazione' => 'Codice fiscale', 'valore' => null],
            ],
        ]));
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', ModelloEsportazione::class);
        abort_if($this->associazione() === null, 403, 'Scegli prima un\'associazione.');

        ModelloEsportazione::query()->create($this->dati($request) + ['associazione_id' => ModelloEsportazione::currentAssociazioneId()]);

        return redirect()->route('modelli-esportazione.index')->with('success', 'Modello salvato. Lo trovi in «Con modello» negli elenchi.');
    }

    public function edit(Request $request, ModelloEsportazione $modello): View
    {
        $this->authorize('update', $modello);

        return $this->modulo($request, $modello);
    }

    public function update(Request $request, ModelloEsportazione $modello): RedirectResponse
    {
        $this->authorize('update', $modello);
        $modello->update($this->dati($request));

        return redirect()->route('modelli-esportazione.index')->with('success', 'Modello aggiornato.');
    }

    public function duplica(Request $request, ModelloEsportazione $modello): RedirectResponse
    {
        $this->authorize('view', $modello);

        $copia = $modello->replicate();
        $copia->forceFill(['user_id' => $this->utente($request)->id, 'nome' => mb_substr('Copia di '.$modello->nome, 0, 120)])->save();

        return redirect()->route('modelli-esportazione.edit', $copia)->with('success', 'Copia creata: la vedi solo tu finché non la condividi.');
    }

    public function destroy(ModelloEsportazione $modello): RedirectResponse
    {
        $this->authorize('delete', $modello);
        $modello->delete();

        return redirect()->route('modelli-esportazione.index')->with('success', 'Modello eliminato.');
    }

    private function modulo(Request $request, ModelloEsportazione $modello): View
    {
        return view('soci.modelli-esportazione.form', [
            'modello' => $modello,
            'gruppi' => $this->campi->disponibili($this->utente($request), $this->associazione()),
        ]);
    }

    /** @return array<string, mixed> */
    private function dati(Request $request): array
    {
        $utente = $this->utente($request);
        $campi = array_merge(...array_values(array_map(array_keys(...), $this->campi->disponibili($utente, $this->associazione()))));

        $dati = $request->validate([
            'nome' => ['required', 'string', 'max:120'],
            'formato' => ['required', Rule::in(array_keys(ModelloEsportazione::FORMATI))],
            'separatore' => ['required', Rule::in(array_keys(ModelloEsportazione::SEPARATORI))],
            'formato_data' => ['required', Rule::in(array_keys(ModelloEsportazione::FORMATI_DATA))],
            'colonne' => ['required', 'array', 'max:'.ModelloEsportazione::MAX_COLONNE],
            'colonne.*.campo' => ['required', 'string', Rule::in($campi)],
            'colonne.*.intestazione' => ['required', 'string', 'max:120'],
            'colonne.*.valore' => ['nullable', 'string', 'max:200'],
        ], [
            'colonne.required' => 'Aggiungi almeno una colonna.',
            'colonne.*.campo.in' => 'Una colonna usa un campo che non esiste più o che non puoi esportare: toglila.',
            'colonne.*.intestazione.required' => 'Ogni colonna ha bisogno di un\'intestazione.',
        ]);

        // L'ordine delle colonne è quello in cui arrivano dalla pagina
        $colonne = [];
        foreach ($dati['colonne'] as $c) {
            $colonne[] = ['campo' => $c['campo'], 'intestazione' => $c['intestazione'], 'valore' => $c['campo'] === CampiEsportazione::FISSO ? (string) ($c['valore'] ?? '') : null];
        }

        return ['colonne' => $colonne, 'con_intestazioni' => $request->boolean('con_intestazioni'),
            'user_id' => $request->boolean('condiviso') && $utente->can('condividi', ModelloEsportazione::class) ? null : $utente->id,
        ] + $dati;
    }

    private function associazione(): ?Associazione
    {
        return Associazione::query()->find(ModelloEsportazione::currentAssociazioneId());
    }

    private function utente(Request $request): Utente
    {
        /** @var Utente $utente */
        $utente = $request->user();

        return $utente;
    }
}
