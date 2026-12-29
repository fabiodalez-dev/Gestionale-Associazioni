<?php

namespace App\Http\Controllers\Membri;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\Attrezzatura;
use App\Models\PrestitoAttrezzatura;
use App\Models\RichiestaPrestito;
use App\Services\SpaziRisorse\PrestitiSoci;
use App\Settings\PrestitiSettings;
use App\Support\SocioInPagina;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Prestiti nelle tre aree dei soci: catalogo, richieste, proroghe. Spenti, si vede solo quello che si ha in casa. */
class PrestitiController extends Controller
{
    public function __construct(private readonly PrestitiSoci $prestiti) {}

    public function index(Request $request, ?Associazione $associazione = null): View
    {
        $pagina = SocioInPagina::da($request);
        $impostazioni = $pagina->associazione()->impostazioni(PrestitiSettings::class);
        $inCasa = $this->inCasa($pagina)->attivi()->with(['attrezzatura' => fn ($q) => $q->withoutGlobalScopes()])->orderBy('restituzione_prevista')->get();
        $richieste = $this->richieste($pagina)->with(['attrezzatura' => fn ($q) => $q->withoutGlobalScopes()])
            ->where(fn (Builder $q) => $q->whereIn('stato', RichiestaPrestito::APERTE)->orWhere(fn (Builder $n) => $n->where('stato', RichiestaPrestito::RIFIUTATA)->where('chiusa_il', '>=', now()->subMonth())))
            ->orderBy('created_at')->get();
        abort_unless($impostazioni->attivi || $inCasa->isNotEmpty(), 404);

        $cerca = $request->query('cerca');
        $categoria = $request->query('categoria');
        $catalogo = $this->prestiti->catalogo($pagina->associazione());
        $beni = (clone $catalogo)->with(['media', 'spazio' => fn ($q) => $q->withoutGlobalScopes()])
            ->when(is_string($cerca) && trim($cerca) !== '', fn (Builder $q) => $q->where(fn (Builder $w) => $w->where('nome', 'like', '%'.addcslashes(trim((string) $cerca), '%_\\').'%')->orWhere('descrizione', 'like', '%'.addcslashes(trim((string) $cerca), '%_\\').'%')))
            ->when(is_string($categoria) && $categoria !== '', fn (Builder $q) => $q->where('categoria', $categoria))
            ->orderBy('nome')->orderBy('id')->paginate(24)->withQueryString();

        return view('membri.prestiti', $pagina->vista() + [
            'impostazioni' => $impostazioni,
            'inCasa' => $inCasa->map(fn (PrestitoAttrezzatura $p): array => ['prestito' => $p, 'fermo' => $this->prestiti->motivoSenzaProroga($p, $impostazioni)]),
            'richieste' => $richieste,
            'beni' => $beni->through(fn (Attrezzatura $a): array => ['bene' => $a, 'liberi' => $this->prestiti->liberi($a), 'coda' => $this->prestiti->inCoda($a)]),
            'categorie' => $catalogo->distinct()->orderBy('categoria')->pluck('categoria'),
            'occupati' => $inCasa->pluck('attrezzatura_id')->merge($richieste->whereIn('stato', RichiestaPrestito::APERTE)->pluck('attrezzatura_id')),
        ]);
    }

    public function store(Request $request, ?Associazione $associazione = null): RedirectResponse
    {
        $pagina = SocioInPagina::da($request);
        abort_unless($pagina->associazione()->impostazioni(PrestitiSettings::class)->attivi, 404);
        $dati = $request->validate(['bene' => ['required', 'uuid'], 'nota' => ['nullable', 'string', 'max:500']], [], ['nota' => __('nota')]);
        $this->prestiti->chiedi($pagina, $dati['bene'], $dati['nota'] ?? null);

        return redirect($pagina->rotta('prestiti'))->with('success', __('Richiesta inviata: ti scriviamo quando puoi ritirarlo.'));
    }

    public function rinuncia(Request $request, ?Associazione $associazione = null): RedirectResponse
    {
        $pagina = SocioInPagina::da($request);
        $richiesta = $this->richieste($pagina)->findOrFail((string) $request->route('richiesta'));
        abort_unless($pagina->scrittaDaMe($richiesta->account_id, $richiesta->da_tutore), 404);
        $this->prestiti->rinuncia($richiesta);

        return redirect($pagina->rotta('prestiti'))->with('success', __('Richiesta annullata.'));
    }

    public function proroga(Request $request, ?Associazione $associazione = null): RedirectResponse
    {
        $pagina = SocioInPagina::da($request);
        $prestito = $this->prestiti->prorogaDelSocio($this->inCasa($pagina)->findOrFail((string) $request->route('prestito')), $pagina->associazione());

        return redirect($pagina->rotta('prestiti'))->with('success', __('Puoi tenerlo fino al :data.', ['data' => $prestito->restituzione_prevista->format('d/m/Y')]));
    }

    public function foto(Request $request, ?Associazione $associazione = null): StreamedResponse
    {
        $pagina = SocioInPagina::da($request);
        $foto = $this->prestiti->catalogo($pagina->associazione())->findOrFail((string) $request->route('bene'))->getFirstMedia(Attrezzatura::COLLEZIONE_FOTO) ?? abort(404);

        return Storage::disk($foto->disk)->response($foto->getPathRelativeToRoot(), $foto->file_name, ['Content-Type' => $foto->mime_type, 'Cache-Control' => 'private, max-age=3600']);
    }

    /** @return Builder<PrestitoAttrezzatura> */
    private function inCasa(SocioInPagina $pagina): Builder
    {
        return PrestitoAttrezzatura::allTenants()->withoutGlobalScope('sede')->where('associazione_id', $pagina->socio->associazione_id)->where('socio_id', $pagina->socio->id);
    }

    /**
     * Tutte quelle per questo socio, perché contano nel massimo; la risposta e
     * la rinuncia sono solo di chi l'ha scritta (SocioInPagina::scrittaDaMe).
     *
     * @return Builder<RichiestaPrestito>
     */
    private function richieste(SocioInPagina $pagina): Builder
    {
        return RichiestaPrestito::allTenants()->withoutGlobalScope('sede')->where('associazione_id', $pagina->socio->associazione_id)->where('socio_id', $pagina->socio->id);
    }
}
