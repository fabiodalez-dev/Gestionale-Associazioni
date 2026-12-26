<?php

namespace App\Http\Controllers\Struttura;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\TagAssociazione;
use App\Models\Utente;
use App\Services\Plugin\AmbitiPlugin;
use App\Services\Plugin\CatalogoPlugin;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Tag delle associazioni: solo super admin, con la stessa policy della pagina «Associazioni». */
class TagAssociazioneController extends Controller
{
    public function index(AmbitiPlugin $ambiti, CatalogoPlugin $catalogo): View
    {
        Gate::authorize('viewAny', Associazione::class);
        $tag = TagAssociazione::query()->with('associazioni:id,nome')->orderBy('nome')->get();
        $plugin = $catalogo->elenco();

        return view('struttura.associazioni.tag', [
            'tag' => $tag,
            'plugin' => $tag->mapWithKeys(fn (TagAssociazione $t): array => [$t->id => array_map(fn (string $nome): string => $plugin[$nome]['manifesto']->titolo ?? $nome, array_values(array_filter($ambiti->conTag($t), fn (string $nome): bool => isset($plugin[$nome]['manifesto']))))])->all(),
            'associazioni' => Associazione::query()->orderBy('nome')->get(['id', 'nome']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('viewAny', Associazione::class);
        $dati = $this->valida($request, null);
        $tag = DB::transaction(function () use ($dati): TagAssociazione {
            $tag = TagAssociazione::query()->create(['nome' => $dati['nome']]);
            $tag->associazioni()->sync($dati['associazioni'] ?? []);

            return $tag;
        });
        $this->registra($request, $tag, 'created', 'Tag di associazioni creato');

        return $this->torna()->with('success', "Tag «{$tag->nome}» creato.");
    }

    public function update(Request $request, TagAssociazione $tag): RedirectResponse
    {
        Gate::authorize('viewAny', Associazione::class);
        $dati = $this->valida($request, $tag);
        DB::transaction(function () use ($tag, $dati): void {
            $tag->update(['nome' => $dati['nome']]);
            $tag->associazioni()->sync($dati['associazioni'] ?? []);
        });
        $this->registra($request, $tag, 'updated', 'Tag di associazioni modificato');

        return $this->torna()->with('success', "Tag «{$tag->nome}» salvato.");
    }

    public function destroy(Request $request, TagAssociazione $tag): RedirectResponse
    {
        Gate::authorize('viewAny', Associazione::class);
        $this->registra($request, $tag, 'deleted', 'Tag di associazioni eliminato');
        $tag->delete();

        return $this->torna()->with('success', "Tag «{$tag->nome}» eliminato. Le associazioni restano.");
    }

    /** @return array{nome: string, associazioni?: list<string>} */
    private function valida(Request $request, ?TagAssociazione $tag): array
    {
        /** @var array{nome: string, associazioni?: list<string>} */
        return $request->validateWithBag($tag->id ?? 'nuovo', [
            'nome' => ['required', 'string', 'max:60', Rule::unique('tag_associazioni', 'nome')->ignore($tag)],
            'associazioni' => ['nullable', 'array', 'list'],
            'associazioni.*' => ['string', Rule::exists('associazioni', 'id')],
        ], ['nome.unique' => 'C\'è già un tag con questo nome.']);
    }

    /** Il tag è il soggetto della riga: così resta all'installazione e non finisce nel registro di un'associazione. */
    private function registra(Request $request, TagAssociazione $tag, string $evento, string $testo): void
    {
        $utente = $request->user();
        activity('accessi')->causedBy($utente instanceof Utente ? $utente : null)->performedOn($tag)->event($evento)
            ->withProperties(['nome' => $tag->nome, 'associazioni' => $tag->associazioni()->pluck('nome')->all()])->log($testo);
    }

    private function torna(): RedirectResponse
    {
        return redirect()->route('associazioni.tag.index');
    }
}
