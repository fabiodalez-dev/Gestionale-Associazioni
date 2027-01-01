<?php

namespace App\Http\Controllers\Membri;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\PresenzaSede;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Asd\CarnetService;
use App\Services\Asd\EsitoScalo;
use App\Services\Membri\RegistroPresenzeService;
use App\Services\Tessere\IdentificaSocio;
use App\Services\Tessere\RicercaSociCheckinService;
use App\Services\Tessere\SocioNonAmmessoException;
use App\Support\OraItaliana;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Registro presenze in sede (issue #49): kiosk fullscreen all'ingresso della
 * sede (tessera, ricerca per nome, ospite), riepilogo e statistiche.
 *
 * Con più sedi il kiosk chiede quale e la tiene in sessione; le sedi
 * proposte sono quelle del perimetro dell'operatore (scope di Sede).
 * Il kiosk usa ScannerSecurityHeaders (fotocamera), come checkin-kiosk.
 */
class PresenzeSedeController extends Controller
{
    use AuthorizesRequests;

    public const SESSIONE_SEDE = 'presenze_sede_id';

    public function __construct(
        private readonly RegistroPresenzeService $registro,
        private readonly IdentificaSocio $identifica,
        private readonly CarnetService $carnet,
    ) {}

    public function kiosk(Request $request): View
    {
        $this->authorize('create', PresenzaSede::class);

        $sedi = $this->sedi();
        $sede = $this->sedeCorrente($request, $sedi);

        return view('membri.presenze-kiosk', [
            'sedi' => $sedi,
            'sede' => $sede,
            'deveScegliereSede' => $sedi->count() > 1 && $sede === null,
            'oggi' => $this->registro->oggi($sede),
            'puoRiepilogo' => $request->user()?->can('viewAny', PresenzaSede::class) ?? false,
        ]);
    }

    /** Scelta della sede del kiosk (tenuta in sessione). */
    public function scegliSede(Request $request): RedirectResponse
    {
        $this->authorize('create', PresenzaSede::class);

        $dati = $request->validate([
            'sede_id' => ['required', 'uuid', Rule::in($this->sedi()->modelKeys())],
        ]);

        $request->session()->put(self::SESSIONE_SEDE, $dati['sede_id']);

        return redirect()->route('presenze-sede.kiosk');
    }

    /** Registra un ingresso (JSON per il kiosk). */
    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', PresenzaSede::class);

        $validatore = validator($request->all(), [
            'metodo' => ['required', Rule::in(PresenzaSede::METODI)],
            'tessera_id' => ['nullable', 'uuid'],
            'numero_tessera' => ['nullable', 'string', 'max:50'],
            'numero_socio' => ['nullable', 'string', 'max:50'],
            'socio_id' => ['nullable', 'uuid', 'required_if:metodo,'.PresenzaSede::METODO_NOME],
            'nome_ospite' => ['nullable', 'string', 'min:2', 'max:150', 'required_if:metodo,'.PresenzaSede::METODO_OSPITE],
            'motivo' => ['nullable', 'string', 'max:255'],
        ], [
            'socio_id.required_if' => 'Scegli il socio dall\'elenco.',
            'nome_ospite.required_if' => 'Scrivi il nome dell\'ospite.',
        ]);

        if ($validatore->fails()) {
            return response()->json([
                'success' => false,
                'error' => $validatore->errors()->first(),
                'errors' => $validatore->errors()->toArray(),
                'code' => 'validation_error',
            ], 422);
        }
        $dati = $validatore->validated();

        $sedi = $this->sedi();
        $sede = $this->sedeCorrente($request, $sedi);
        if ($sedi->count() > 1 && $sede === null) {
            return response()->json([
                'success' => false,
                'error' => 'Scegli prima la sede del kiosk.',
                'code' => 'sede_mancante',
            ], 409);
        }

        /** @var Utente $operatore */
        $operatore = $request->user();

        try {
            if ($dati['metodo'] === PresenzaSede::METODO_OSPITE) {
                $esito = $this->registro->registraOspite(
                    (string) PresenzaSede::currentAssociazioneId(),
                    (string) $dati['nome_ospite'],
                    $dati['motivo'] ?? null,
                    $sede,
                    $operatore,
                );

                return $this->risposta($esito, $sede, (string) $esito['presenza']->nome_ospite, null);
            }

            // Modalità ASD: con l'ambito "solo lezioni" il certificato non
            // conta per le presenze in sede
            $asd = Associazione::query()->find(PresenzaSede::currentAssociazioneId())?->asd();
            $certificato = $asd === null || ! $asd->attiva || $asd->certificatoPerCheckin(false);

            try {
                // Ricerca per nome: solo il socio scelto; tessera: solo i codici letti
                $socio = $this->identifica->identifica($dati['metodo'] === PresenzaSede::METODO_NOME
                    ? ['socio_id' => $dati['socio_id']]
                    : Arr::except($dati, ['socio_id']), $certificato);
            } catch (SocioNonAmmessoException $e) {
                // Chi non vede il socio (addetto, volontario) riceve il rifiuto
                // generico, come allo scanner degli eventi
                return $e->rispostaPer($operatore);
            }

            // Scalo dal carnet all'ingresso (modalità ASD, solo se scelto
            // nelle configurazioni): uno per presenza, mai un rifiuto. Nella
            // stessa transazione della presenza: se fallisce, la presenza non
            // resta senza scalo. Anche su una presenza duplicata: lo scalo è
            // idempotente (già scalato = nulla)
            $scalo = null;
            $esito = $this->registro->registraSocio($socio, $sede, $dati['metodo'], $operatore, function (PresenzaSede $presenza) use ($socio, $operatore, &$scalo): void {
                $scalo = $this->carnet->scalaPerPresenza($socio, $presenza, $operatore);
            });

            // Avvisi sul certificato medico (modalità ASD): dato sanitario,
            // solo a chi può vedere il socio
            $avvisi = $operatore->can('view', $socio) ? $this->identifica->avvisi($socio, $certificato) : [];

            if ($scalo?->senzaIngressi()) {
                $avvisi[] = EsitoScalo::avvisoSenzaIngressi();
            }

            return $this->risposta($esito, $sede, $socio->nome_completo, $socio, $avvisi, $scalo);
        } catch (LockTimeoutException) {
            // Un'altra registrazione della stessa persona tiene il lock da oltre 5 s:
            // il kiosk mostra il messaggio invece di un 500
            return response()->json([
                'success' => false,
                'error' => 'Registrazione in corso per la stessa persona: riprova tra qualche secondo.',
                'code' => 'occupato',
            ], 409);
        }
    }

    /**
     * Ricerca dei soci per nome (menu del kiosk). Solo i soci attivi, gli
     * unici che il kiosk registra: chi usa il kiosk senza vedere l'anagrafica
     * (il volontario all'ingresso) non deve scoprire radiati o deceduti, né
     * cercare per email o telefono.
     */
    public function cerca(Request $request, RicercaSociCheckinService $ricerca): JsonResponse
    {
        $this->authorize('create', PresenzaSede::class);

        return response()->json([
            'risultati' => $ricerca->cerca(
                (string) $request->query('q', ''),
                function (Builder $query): void {
                    $query->where('stato', Socio::STATO_ATTIVO);
                },
                $request->user()?->can('viewAny', Socio::class) ?? false,
            ),
        ]);
    }

    /** Riepilogo: oggi, per giorno, per fascia oraria, soci più presenti. */
    public function riepilogo(Request $request): View
    {
        $this->authorize('viewAny', PresenzaSede::class);

        $sedi = $this->sedi();
        $filtri = $request->validate([
            'sede_id' => ['nullable', 'uuid', Rule::in($sedi->modelKeys())],
            'da' => ['nullable', 'date'],
            'a' => ['nullable', 'date', 'after_or_equal:da'],
        ]);

        $sede = isset($filtri['sede_id']) ? $sedi->firstWhere('id', $filtri['sede_id']) : null;
        $a = isset($filtri['a']) ? Carbon::parse($filtri['a']) : OraItaliana::giorno();
        $da = isset($filtri['da']) ? Carbon::parse($filtri['da']) : $a->copy()->subDays(29);
        // Al massimo un anno, per non costruire serie enormi
        if ($da->diffInDays($a) > 366) {
            $da = $a->copy()->subDays(366);
        }

        // Ultimi ingressi dello stesso periodo del riepilogo
        $ultimi = PresenzaSede::query()
            ->with(['socio:id,nome,cognome,numero_socio', 'sede:id,nome'])
            ->when($sede !== null, fn ($q) => $q->where('sede_id', $sede?->id))
            ->whereBetween('entrata_at', [$da->copy()->startOfDay(), $a->copy()->endOfDay()])
            ->orderByDesc('entrata_at')
            ->limit(50)
            ->get();

        return view('membri.presenze-riepilogo', [
            'sedi' => $sedi,
            'sede' => $sede,
            'da' => $da,
            'a' => $a,
            'riepilogo' => $this->registro->riepilogo($sede, $da, $a),
            'ultimi' => $ultimi,
        ]);
    }

    public function destroy(Request $request, PresenzaSede $presenza): JsonResponse|RedirectResponse
    {
        $this->authorize('delete', $presenza);

        $presenza->delete();

        if ($request->expectsJson()) {
            return response()->json(['success' => true]);
        }

        return back()->with('success', 'Presenza eliminata.');
    }

    /**
     * @return Collection<int, Sede>
     */
    private function sedi(): Collection
    {
        return Sede::query()->orderBy('nome')->get(['id', 'nome', 'associazione_id']);
    }

    /**
     * Sede del kiosk: l'unica disponibile, oppure quella scelta in sessione
     * (se è ancora nel perimetro dell'operatore). Null se non ci sono sedi
     * o se, con più sedi, non è ancora stata scelta.
     *
     * @param  Collection<int, Sede>  $sedi
     */
    private function sedeCorrente(Request $request, Collection $sedi): ?Sede
    {
        if ($sedi->count() === 1) {
            return $sedi->first();
        }

        $scelta = $request->session()->get(self::SESSIONE_SEDE);

        return $scelta !== null ? $sedi->firstWhere('id', $scelta) : null;
    }

    /**
     * @param  array{presenza: PresenzaSede, duplicata: bool}  $esito
     * @param  list<string>  $avvisi
     */
    private function risposta(array $esito, ?Sede $sede, string $nome, ?Socio $socio, array $avvisi = [], ?EsitoScalo $scalo = null): JsonResponse
    {
        return response()->json(($avvisi !== [] ? ['avvisi' => $avvisi] : []) + [
            'success' => true,
            'duplicata' => $esito['duplicata'],
            'message' => trim(($esito['duplicata'] ? 'Ingresso già registrato da pochi minuti. ' : 'Ingresso registrato. ')
                .($scalo?->messaggio() ?? '')),
            'nome' => $nome,
            'socio' => $socio ? [
                'nome' => $socio->nome,
                'cognome' => $socio->cognome,
                'numero_socio' => $socio->numero_socio,
            ] : null,
            'oggi' => $this->registro->oggi($sede),
        ]);
    }
}
