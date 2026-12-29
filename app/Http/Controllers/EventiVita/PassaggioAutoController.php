<?php

namespace App\Http\Controllers\EventiVita;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\Convocazione;
use App\Models\Evento;
use App\Models\PassaggioAuto;
use App\Models\Socio;
use App\Services\EventiVita\PassaggiAuto;
use App\Settings\VitaSocialeSettings;
use App\Support\PerimetroSedi;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/** Per chi organizza: le auto di ogni evento o gara e chi è ancora a piedi. I telefoni non ci sono. */
class PassaggioAutoController extends Controller
{
    use AuthorizesRequests;

    public function index(Request $request, PassaggiAuto $passaggi): View
    {
        $this->authorize('viewAny', Evento::class);
        $associazione = $this->associazione($request);
        $attivi = PassaggiAuto::attivi($associazione);
        $voci = $attivi ? $passaggi->conPassaggi($associazione) : new Collection;
        // Gli eventi con il filtro della sede, le gare con il permesso dei corsi
        $eventi = Evento::query()->whereKey($voci->whereInstanceOf(Evento::class)->pluck('id')->all())->pluck('id');
        $voci = $voci->filter(fn (Evento|Convocazione $v): bool => $v instanceof Evento ? $eventi->contains($v->id) : ($request->user()?->can('view', $v) ?? false))
            ->map(fn (Evento|Convocazione $v): array => ['voce' => $v, 'passaggi' => $passaggi->per($v), 'aPiedi' => $passaggi->aPiedi($v)])
            ->values();

        return view('eventi-vita.passaggi', [
            'attivi' => $attivi,
            'puoAccendere' => $this->puoAccendere($request),
            'voci' => $voci,
            // Con il filtro della sede: chi è di altre sedi si conta soltanto
            'nomi' => Socio::query()->whereKey($voci->flatMap(fn (array $r) => $r['aPiedi']->merge($r['passaggi']->pluck('socio_id'))
                ->merge($r['passaggi']->flatMap(fn (PassaggioAuto $p) => $p->occupati->pluck('socio_id'))))->unique()->all())->get()->pluck('nome_completo', 'id'),
        ]);
    }

    public function impostazioni(Request $request): RedirectResponse
    {
        abort_unless($this->puoAccendere($request), 403);
        $request->validate(['passaggi' => ['boolean']]);
        $this->associazione($request)->impostazioni(VitaSocialeSettings::class)->aggiorna(['passaggi' => $request->boolean('passaggi')]);

        return redirect()->route('passaggi.index')->with('success', $request->boolean('passaggi') ? 'Acceso: i soci vedono «Passaggi in auto».' : 'Spento.');
    }

    private function puoAccendere(Request $request): bool
    {
        $utente = $request->user();

        return $utente !== null && ($utente->isSuperAdmin() || ($utente->can('eventi.update') && PerimetroSedi::sediDi($utente) === null));
    }

    private function associazione(Request $request): Associazione
    {
        return Associazione::query()->findOrFail(session('associazione_id') ?? $request->user()?->associazione_id);
    }
}
