<?php

namespace App\Http\Controllers\VolontariTurni;

use App\Http\Controllers\Controller;
use App\Http\Requests\VolontariTurni\PosizioneSitoRequest;
use App\Http\Requests\VolontariTurni\StoreMansioneRequest;
use App\Models\Associazione;
use App\Models\Mansione;
use App\Models\Sede;
use App\Services\VolontariTurni\CandidatureVolontari;
use App\Settings\TelegramSettings;
use App\Support\PerimetroSedi;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/**
 * Gestione mansioni/competenze del volontariato (f.2 del piano
 * "Organizzazione 3"): tassonomia di configurazione del tenant.
 */
class MansioneController extends Controller
{
    use AuthorizesRequests;

    public function index(): View
    {
        $this->authorize('viewAny', Mansione::class);

        $mansioni = Mansione::query()
            ->withCount('soci')
            ->orderBy('nome')
            ->get();

        $associazione = Associazione::query()->find(Mansione::currentAssociazioneId());

        return view('volontari-turni.mansioni.index', [
            'mansioni' => $mansioni,
            'sedi' => Sede::query()->orderBy('nome')->get(['id', 'nome']),
            'soloAlcuneSedi' => PerimetroSedi::limitato(),
            'telegram' => $associazione?->impostazioni(TelegramSettings::class)->attivoEConfigurato() ?? false,
            'paginaSito' => $associazione?->isVisibilePubblicamente() ? route('pubblico.volontariato.index', $associazione->slug) : null,
        ]);
    }

    public function store(StoreMansioneRequest $request): RedirectResponse
    {
        $this->authorize('create', Mansione::class);

        Mansione::create([
            'nome' => $request->validated('nome'),
            'descrizione' => $request->validated('descrizione'),
        ]);

        return redirect()
            ->route('mansioni.index')
            ->with('success', 'Mansione creata.');
    }

    public function update(StoreMansioneRequest $request, Mansione $mansione): RedirectResponse
    {
        $this->authorize('update', $mansione);

        $mansione->update([
            'nome' => $request->validated('nome'),
            'descrizione' => $request->validated('descrizione'),
        ]);

        return redirect()
            ->route('mansioni.index')
            ->with('success', 'Mansione aggiornata.');
    }

    /** Mostra la mansione tra le posizioni aperte del sito, o la toglie. */
    public function sito(PosizioneSitoRequest $request, Mansione $mansione, CandidatureVolontari $candidature): RedirectResponse
    {
        $this->authorize('update', $mansione);
        $pubblica = $request->boolean('pubblica');
        $mansione->update(['pubblica' => $pubblica] + $request->safe()->only(['impegno', 'cosa_serve', 'sede_id']));
        $mesi = $pubblica ? $candidature->preparaConservazione(Associazione::query()->findOrFail($mansione->associazione_id)) : null;

        return redirect()->route('mansioni.index')->with('success', ($pubblica ? 'La posizione è sul sito.' : 'La posizione non è sul sito.')
            .($mesi === null ? '' : " Le candidature chiuse si potranno cancellare dopo {$mesi} mesi: cambi il tempo in Conservazione dei dati."));
    }

    public function destroy(Mansione $mansione): RedirectResponse
    {
        $this->authorize('delete', $mansione);

        $mansione->delete();

        return redirect()
            ->route('mansioni.index')
            ->with('success', 'Mansione eliminata.');
    }
}
