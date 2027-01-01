<?php

namespace App\Http\Controllers\Beneficiari;

use App\Http\Controllers\Controller;
use App\Models\Bando;
use App\Models\Beneficiario;
use App\Models\Intervento;
use App\Models\Progetto;
use App\Models\Socio;
use App\Models\TipoServizio;
use App\Models\Utente;
use App\Models\VolontarioRegistro;
use App\Services\Beneficiari\ServiziErogati;
use App\Support\CellaSicura;
use App\Support\OraItaliana;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Servizi dati ai beneficiari: consegna con codice o tessera, tipi e numeri. */
class InterventoController extends Controller
{
    use AuthorizesRequests;

    /** Pagina per chi consegna: si cerca il codice o si inquadra la tessera. */
    public function consegna(Request $request): View|RedirectResponse
    {
        $this->authorize('consegnare', Beneficiario::class);
        $codice = mb_strtoupper(trim((string) $request->query('codice')));
        if ($codice === '') {
            return view('beneficiari.consegna', ['beneficiario' => null, 'codice' => '']);
        }
        $beneficiario = Beneficiario::query()->whereNull('chiuso_il')->where('codice', $codice)->first();

        return $beneficiario === null
            ? redirect()->route('beneficiari.consegna')->withErrors(['codice' => 'Nessuna scheda aperta con questo codice.'])
            : $this->pagina($beneficiario);
    }

    /** Dal QR della tessera. */
    public function ritiro(string $token): View|RedirectResponse
    {
        $this->authorize('consegnare', Beneficiario::class);
        $beneficiario = Beneficiario::query()->whereNull('chiuso_il')->where('token', $token)->first();

        return $beneficiario === null
            ? redirect()->route('beneficiari.consegna')->withErrors(['codice' => 'Questa tessera non vale più.'])
            : $this->pagina($beneficiario);
    }

    public function store(Request $request, Beneficiario $beneficiario): RedirectResponse
    {
        $this->authorize('consegnare', Beneficiario::class);
        $dati = $request->validate([
            'tipo_servizio_id' => ['required', 'uuid'],
            'data' => ['required', 'date_format:Y-m-d', 'after:2000-01-01', 'before_or_equal:'.now('Europe/Rome')->toDateString()],
            'quantita' => ['required', 'numeric', 'min:0.01', 'max:99999'],
            'progetto_id' => ['nullable', 'uuid'],
            'socio_id' => ['nullable', 'uuid'],
            'ripeti' => ['nullable', 'boolean'],
        ], [], ['tipo_servizio_id' => 'servizio', 'quantita' => 'quantità', 'progetto_id' => 'progetto', 'socio_id' => 'volontario']);
        $tipo = TipoServizio::query()->where('attivo', true)->find($dati['tipo_servizio_id'])
            ?? throw ValidationException::withMessages(['tipo_servizio_id' => 'Scegli un servizio dall\'elenco.']);
        $progetto = isset($dati['progetto_id']) ? $this->progetti()->firstWhere('id', $dati['progetto_id'])
            ?? throw ValidationException::withMessages(['progetto_id' => 'Scegli un progetto dall\'elenco.']) : null;
        // Chi vede solo i codici non sceglie il volontario
        $volontario = isset($dati['socio_id']) && Gate::allows('viewAny', Beneficiario::class) ? $this->volontari()->firstWhere('id', $dati['socio_id'])
            ?? throw ValidationException::withMessages(['socio_id' => 'Scegli un volontario attivo.']) : null;

        DB::transaction(function () use ($beneficiario, $tipo, $progetto, $volontario, $dati, $request): void {
            $beneficiario = Beneficiario::query()->lockForUpdate()->findOrFail($beneficiario->id);
            if ($beneficiario->chiuso_il !== null) {
                throw ValidationException::withMessages(['data' => 'La scheda è chiusa.']);
            }
            if (! $request->boolean('ripeti') && $beneficiario->interventi()->where('tipo_servizio_id', $tipo->id)->whereDate('data', $dati['data'])->exists()) {
                throw ValidationException::withMessages(['ripeti' => 'Questo servizio risulta già dato in quel giorno. Se è giusto, conferma con la casella.']);
            }
            Intervento::query()->create([
                'associazione_id' => $beneficiario->associazione_id,
                'beneficiario_id' => $beneficiario->id,
                'tipo_servizio_id' => $tipo->id,
                'progetto_id' => $progetto?->id,
                'socio_id' => $volontario?->id,
                'data' => $dati['data'],
                'quantita' => $dati['quantita'],
                'registrato_da' => (string) $request->user()?->nome_completo,
            ]);
        });

        return redirect()->route('beneficiari.consegna', ['codice' => $beneficiario->codice])->with('success', $tipo->nome.' registrato per '.$beneficiario->codice.'.');
    }

    public function destroy(Intervento $intervento): RedirectResponse
    {
        $beneficiario = Beneficiario::query()->findOrFail($intervento->beneficiario_id);
        $this->authorize('update', $beneficiario);
        $intervento->delete();
        // Cambia i numeri dei rendiconti: resta scritto chi l'ha tolto
        activity('accessi')->causedBy(auth()->user())->performedOn($beneficiario)->event('eliminato')
            ->withProperties(['servizio' => $intervento->tipo?->nome, 'data' => $intervento->data->toDateString(), 'quantita' => $intervento->quantita])
            ->log('Servizio tolto da una scheda');

        return redirect()->route('beneficiari.edit', $beneficiario)->with('success', 'Servizio tolto.');
    }

    public function salvaTipo(Request $request, ?TipoServizio $tipo = null): RedirectResponse
    {
        $this->authorize('create', Beneficiario::class);
        $dati = $request->validate([
            'nome' => ['required', 'string', 'max:100', Rule::unique('tipi_servizio', 'nome')->where('associazione_id', (string) session('associazione_id'))->ignore($tipo?->id)],
            'unita' => ['required', 'string', 'max:30'],
        ], [], ['unita' => 'unità']);
        $dati['attivo'] = $tipo === null || $request->boolean('attivo');
        $tipo === null ? TipoServizio::query()->create($dati + ['associazione_id' => (string) session('associazione_id')]) : $tipo->update($dati);

        return redirect()->route('beneficiari.numeri')->with('success', 'Servizio salvato.');
    }

    /** Numeri per periodo, progetto e bando, senza persone. */
    public function numeri(Request $request, ServiziErogati $servizi): View
    {
        $this->authorize('viewAny', Beneficiario::class);

        return view('beneficiari.numeri', $this->filtri($request, $servizi) + ['tipi' => TipoServizio::query()->orderBy('nome')->get()]);
    }

    public function export(Request $request, ServiziErogati $servizi): StreamedResponse
    {
        $this->authorize('viewAny', Beneficiario::class);
        $filtri = $this->filtri($request, $servizi);

        return response()->streamDownload(function () use ($filtri): void {
            $file = fopen('php://output', 'w');
            if ($file === false) {
                return;
            }
            fwrite($file, "\xEF\xBB\xBF");
            fputcsv($file, ['Servizio', 'Unità', 'Interventi', 'Quantità', 'Beneficiari', 'Persone'], ';', '"', '');
            foreach ($filtri['riepilogo']['servizi'] as $s) {
                $pochi = $s['beneficiari'] < ServiziErogati::SOGLIA;
                fputcsv($file, CellaSicura::riga([$s['nome'], $s['unita'], $s['interventi'], number_format($s['quantita'], 2, ',', ''), $pochi ? 'meno di '.ServiziErogati::SOGLIA : $s['beneficiari'], $pochi ? '' : $s['persone']]), ';', '"', '');
            }
            fclose($file);
        }, 'servizi-'.$filtri['dal'].'-'.$filtri['al'].'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @return array{dal: string, al: string, progettoId: string|null, bandoId: string|null, progetti: Collection<int, Progetto>, bandi: Collection<int, Bando>, riepilogo: array<string, mixed>} */
    private function filtri(Request $request, ServiziErogati $servizi): array
    {
        $dati = $request->validate([
            'dal' => ['nullable', 'date_format:Y-m-d', 'after:2000-01-01'],
            'al' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:dal', 'before:2100-01-01'],
            'progetto' => ['nullable', 'uuid'],
            'bando' => ['nullable', 'uuid'],
            'bando_prima' => ['nullable', 'uuid'],
        ]);
        $progetti = $this->progetti(tutti: true);
        $bandi = Gate::allows('viewAny', Bando::class) ? Bando::query()->whereNotNull('progetto_id')->orderBy('titolo')->get(['id', 'titolo', 'progetto_id', 'spese_dal', 'spese_al']) : new Collection;
        $bando = $bandi->firstWhere('id', $dati['bando'] ?? null);
        // Il bando porta con sé il suo progetto e il suo periodo
        $progettoId = $bando->progetto_id ?? $progetti->firstWhere('id', $dati['progetto'] ?? null)?->id;
        if ($bando !== null && $request->has('bando_prima') && $bando->id !== ($dati['bando_prima'] ?? null)) {
            // Appena scelto dal modulo: le date scritte erano quelle di prima
            unset($dati['dal'], $dati['al']);
        }
        $dal = $dati['dal'] ?? $bando?->spese_dal?->toDateString() ?? now('Europe/Rome')->startOfYear()->toDateString();
        $al = $dati['al'] ?? $bando?->spese_al?->toDateString() ?? now('Europe/Rome')->toDateString();

        return [
            'dal' => $dal, 'al' => max($dal, $al), 'progettoId' => $progettoId, 'bandoId' => $bando?->id,
            'progetti' => $progetti, 'bandi' => $bandi, 'riepilogo' => $servizi->riepilogo($dal, max($dal, $al), $progettoId),
        ];
    }

    private function pagina(Beneficiario $beneficiario): View
    {
        /** @var Utente|null $chi */
        $chi = auth()->user();
        $schede = Gate::allows('viewAny', Beneficiario::class);

        return view('beneficiari.consegna', [
            'beneficiario' => $beneficiario,
            'codice' => $beneficiario->codice,
            'schede' => $schede,
            'tipi' => TipoServizio::query()->where('attivo', true)->orderBy('nome')->get(),
            'progetti' => $this->progetti(),
            'volontari' => $schede ? $this->volontari() : new Collection,
            'ultimi' => $beneficiario->interventi()->with('tipo')->whereDate('data', '>=', Carbon::now('Europe/Rome')->subDays(60)->toDateString())->orderByDesc('data')->limit(5)->get(),
            'operatore' => $chi?->nome_completo,
        ]);
    }

    /** @return Collection<int, Progetto> */
    private function progetti(bool $tutti = false): Collection
    {
        return Progetto::query()
            ->when(! $tutti, fn ($q) => $q->where(fn ($p) => $p->whereNull('al')->orWhereDate('al', '>=', OraItaliana::giorno()->subDays(60))))
            ->orderBy('nome')->get(['id', 'nome'])->toBase();
    }

    /** @return Collection<int, Socio> */
    private function volontari(): Collection
    {
        return Socio::query()->whereIn('id', VolontarioRegistro::query()->attivi()->whereNotNull('socio_id')->select('socio_id'))->orderBy('cognome')->orderBy('nome')->get(['id', 'nome', 'cognome'])->toBase();
    }
}
