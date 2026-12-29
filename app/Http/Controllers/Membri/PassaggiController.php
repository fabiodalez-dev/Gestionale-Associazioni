<?php

namespace App\Http\Controllers\Membri;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\Convocazione;
use App\Models\Evento;
use App\Models\PassaggioAuto;
use App\Models\PostoAuto;
use App\Services\EventiVita\PassaggiAuto;
use App\Support\SocioInPagina;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Passaggi in auto nelle tre aree dei soci. Un minorenne guarda, ma offre e
 * prende posti solo chi ne ha la tutela. I telefoni li vedono solo chi guida e
 * chi ha un posto in quell'auto.
 */
class PassaggiController extends Controller
{
    private const TELEFONO = ['required', 'string', 'max:30', 'regex:/^\+?[0-9 .\/-]{6,}$/'];

    public function __construct(private readonly PassaggiAuto $passaggi) {}

    public function index(Request $request, ?Associazione $associazione = null): View
    {
        $pagina = $this->pagina($request);

        return view('membri.passaggi', $pagina->vista() + [
            'puoAgire' => $pagina->puoConfermare(),
            'telefono' => $pagina->account !== null ? $pagina->account->telefono : $pagina->socio->telefono,
            'voci' => $this->passaggi->delSocio($pagina->socio)->map(fn (Evento|Convocazione $voce): array => $this->voce($pagina, $voce)),
        ]);
    }

    public function store(Request $request, ?Associazione $associazione = null): RedirectResponse
    {
        $pagina = $this->pagina($request, agisce: true);
        $dati = $request->validate([
            'voce' => ['required', 'string', 'max:60'],
            'posti' => ['required', 'integer', 'between:1,8'],
            'partenza' => ['required', 'string', 'max:200'],
            'nota' => ['nullable', 'string', 'max:300'],
            'telefono' => self::TELEFONO,
        ], [], ['posti' => __('posti'), 'partenza' => __('punto di partenza'), 'nota' => __('nota'), 'telefono' => __('telefono')]);
        $this->passaggi->offri($pagina, $dati['voce'], ['posti' => (int) $dati['posti'], 'partenza' => $dati['partenza'], 'nota' => $dati['nota'] ?? null, 'telefono' => $dati['telefono']]);

        return $this->torna($pagina, __('Passaggio offerto. Ti scriviamo quando qualcuno prende un posto.'));
    }

    public function destroy(Request $request, ?Associazione $associazione = null): RedirectResponse
    {
        $pagina = $this->pagina($request, agisce: true);
        $passaggio = $this->passaggio($request, $pagina);
        abort_unless($this->mio($pagina, $passaggio), 404);
        $this->passaggi->ritira($passaggio);

        return $this->torna($pagina, __('Passaggio tolto. Abbiamo avvisato chi aveva un posto.'));
    }

    public function sali(Request $request, ?Associazione $associazione = null): RedirectResponse
    {
        $pagina = $this->pagina($request, agisce: true);
        $passaggio = $this->passaggio($request, $pagina);
        $dati = $request->validate(['telefono' => self::TELEFONO], [], ['telefono' => __('telefono')]);
        $this->passaggi->sali($pagina, $passaggio, $dati['telefono']);

        return $this->torna($pagina, __('Posto preso. Ora vedi il telefono di chi guida.'));
    }

    public function libera(Request $request, ?Associazione $associazione = null): RedirectResponse
    {
        $pagina = $this->pagina($request, agisce: true);
        $posto = PostoAuto::allTenants()->where('associazione_id', $pagina->socio->associazione_id)->findOrFail((string) $request->route('posto'));
        $guido = $this->mio($pagina, PassaggioAuto::allTenants()->findOrFail($posto->passaggio_id));
        abort_unless($guido || $this->mio($pagina, $posto), 404);
        $this->passaggi->libera($posto, $guido);

        return $this->torna($pagina, __('Posto liberato.'));
    }

    /** @return array<string, mixed> */
    private function voce(SocioInPagina $pagina, Evento|Convocazione $voce): array
    {
        $vanno = $this->passaggi->iscritti($voce);
        $righe = $this->passaggi->per($voce)->map(function (PassaggioAuto $p) use ($pagina, $vanno): array {
            $guido = $this->mio($pagina, $p);
            $salgo = $p->occupati->first(fn (PostoAuto $o): bool => $this->mio($pagina, $o));

            return [
                'passaggio' => $p, 'guido' => $guido, 'mioPosto' => $salgo, 'va' => $this->passaggi->va($p, $vanno),
                'telefono' => $guido || $salgo !== null ? $p->telefono : null,
            ];
        });
        $socio = $pagina->socio->id;

        return [
            'voce' => $voce,
            // Le auto di chi si è ritirato restano solo a chi ci aveva un posto, con l'avviso
            'righe' => $righe->filter(fn (array $r): bool => $r['va'] || $r['guido'] || $r['mioPosto'] !== null)->values(),
            'haAuto' => $righe->contains(fn (array $r): bool => $r['passaggio']->socio_id === $socio || $r['passaggio']->occupati->contains('socio_id', $socio)),
        ];
    }

    private function mio(SocioInPagina $pagina, PassaggioAuto|PostoAuto $riga): bool
    {
        return $riga->socio_id === $pagina->socio->id && $pagina->scrittaDaMe($riga->account_id, $riga->da_tutore);
    }

    private function passaggio(Request $request, SocioInPagina $pagina): PassaggioAuto
    {
        return PassaggioAuto::allTenants()->where('associazione_id', $pagina->socio->associazione_id)->findOrFail((string) $request->route('passaggio'));
    }

    private function pagina(Request $request, bool $agisce = false): SocioInPagina
    {
        $pagina = SocioInPagina::da($request);
        abort_unless(PassaggiAuto::attivi($pagina->associazione()), 404);
        abort_if($agisce && ! $pagina->puoConfermare(), 403);

        return $pagina;
    }

    private function torna(SocioInPagina $pagina, string $messaggio): RedirectResponse
    {
        return redirect($pagina->rotta('passaggi'))->with('success', $messaggio);
    }
}
