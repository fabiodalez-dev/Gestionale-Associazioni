<?php

namespace App\Http\Controllers\Moduli;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\ModuloOnline;
use App\Models\Progetto;
use App\Models\RispostaModulo;
use App\Services\Moduli\PuntiSegnalati;
use App\Services\Moduli\RegoleCampo;
use App\Services\RegistroAttivita\Annota;
use App\Support\CellaSicura;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Costruzione dei moduli online e lettura delle risposte. */
class ModuloOnlineController extends Controller
{
    public function index(): View
    {
        Gate::authorize('viewAny', ModuloOnline::class);

        return view('moduli-online.index', ['moduli' => ModuloOnline::query()->withCount('risposte')->orderByDesc('created_at')->paginate(25)]);
    }

    public function create(): View
    {
        Gate::authorize('create', ModuloOnline::class);

        return view('moduli-online.edit', ['modulo' => new ModuloOnline(['accesso' => ModuloOnline::PUBBLICO, 'giorni_conservazione' => 365, 'campi' => []])]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', ModuloOnline::class);
        $modulo = ModuloOnline::query()->create($this->valida($request));

        return redirect()->route('moduli-online.show', $modulo)->with('success', 'Modulo salvato.');
    }

    public function show(Request $request, ModuloOnline $modulo, PuntiSegnalati $punti): View
    {
        Gate::authorize('view', $modulo);
        $stato = $modulo->istruttoria && isset(RispostaModulo::STATI[$request->query('stato')]) ? (string) $request->query('stato') : null;
        $progetti = $modulo->istruttoria && Gate::allows('viewAny', Progetto::class) ? Progetto::query()->orderBy('nome')->get(['id', 'nome']) : collect();
        $risposte = Gate::allows('risposte', $modulo)
            ? $modulo->risposte()->with(['socio' => fn ($q) => $q->withTrashed(), 'media', 'protocollo'])->when($stato, fn ($q) => $q->where('stato', $stato))->latest()->orderBy('id')->paginate(25)->withQueryString()
            : null;

        return view('moduli-online.show', [
            'modulo' => $modulo,
            'risposte' => $risposte,
            'totale' => $modulo->risposte()->count(),
            'stato' => $stato,
            'progetti' => $progetti,
            'campiPunti' => $punti->campi($modulo),
            'associazione' => Associazione::query()->findOrFail($modulo->associazione_id),
        ]);
    }

    public function edit(ModuloOnline $modulo): View
    {
        Gate::authorize('update', $modulo);

        return view('moduli-online.edit', ['modulo' => $modulo]);
    }

    public function update(Request $request, ModuloOnline $modulo): RedirectResponse
    {
        Gate::authorize('update', $modulo);
        $modulo->update($this->valida($request));

        return redirect()->route('moduli-online.show', $modulo)->with('success', 'Modulo salvato.');
    }

    public function destroy(ModuloOnline $modulo): RedirectResponse
    {
        Gate::authorize('delete', $modulo);
        $modulo->delete();

        return redirect()->route('moduli-online.index')->with('success', 'Modulo e risposte eliminati.');
    }

    public function eliminaRisposta(RispostaModulo $risposta): RedirectResponse
    {
        Gate::authorize('delete', $risposta);
        $risposta->delete();

        return redirect()->route('moduli-online.show', $risposta->modulo_id)->with('success', 'Risposta eliminata.');
    }

    /** Appunti dell'associazione su una risposta: ciò che ha scritto la persona non cambia. */
    public function istruttoria(Request $request, RispostaModulo $risposta): RedirectResponse
    {
        Gate::authorize('istruisci', $risposta);
        // «Protocollata» arriva solo dal protocollo
        $stati = array_filter(array_keys(RispostaModulo::STATI), fn (string $s): bool => $s !== RispostaModulo::PROTOCOLLATA || $risposta->protocollo_id !== null);
        $dati = $request->validate([
            'stato' => ['required', Rule::in($stati)],
            'nota_interna' => ['nullable', 'string', 'max:5000'],
            'progetto_id' => Gate::allows('viewAny', Progetto::class)
                ? ['nullable', 'uuid', Rule::exists('progetti', 'id')->where('associazione_id', $risposta->associazione_id)] : ['exclude'],
        ], [], ['nota_interna' => 'nota interna', 'progetto_id' => 'progetto']);
        $risposta->update($dati);

        return redirect()->to(url()->previous(route('moduli-online.show', $risposta->modulo_id)).'#risposta-'.$risposta->id)->with('success', 'Istruttoria salvata.');
    }

    /** I punti verificati, con i soli campi scelti qui. */
    public function geojson(Request $request, ModuloOnline $modulo, PuntiSegnalati $punti): Response
    {
        Gate::authorize('risposte', $modulo);
        abort_unless($modulo->istruttoria && $modulo->haCampo('coordinate'), 404);
        $dati = $request->validate(['campi' => ['array'], 'campi.*' => ['string', Rule::in(array_keys($punti->campi($modulo)))], 'data' => ['boolean'], 'precisione' => ['nullable', Rule::in(['2', '3'])]]);
        $decimali = isset($dati['precisione']) ? (int) $dati['precisione'] : null;
        $geojson = $punti->geojson($modulo, array_values($dati['campi'] ?? []), $request->boolean('data'), $decimali);
        $suffisso = match ($decimali) {
            2 => '-approx-1km',
            3 => '-approx-100m',
            default => '',
        };

        Annota::esportazione($modulo, 'Punti verificati del modulo', count($geojson['features']));

        return response(json_encode($geojson, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), 200, [
            'Content-Type' => 'application/geo+json',
            'Content-Disposition' => 'attachment; filename="'.Str::slug($modulo->titolo).'-punti'.$suffisso.'.geojson"',
        ]);
    }

    public function export(ModuloOnline $modulo): StreamedResponse
    {
        Gate::authorize('risposte', $modulo);
        // Le domande di oggi, poi quelle tolte che hanno ancora risposte
        $colonne = array_column($modulo->campi, 'etichetta', 'id');
        foreach ($modulo->risposte()->toBase()->select('id', 'dati')->lazyById(200) as $riga) {
            $colonne += array_map(fn (array $v): string => $v['etichetta'], (array) json_decode($riga->dati, true));
        }

        Annota::esportazione($modulo, 'Risposte del modulo', $modulo->risposte()->count());

        return response()->streamDownload(function () use ($modulo, $colonne): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, CellaSicura::riga(['Inviata il', 'Numero socio', 'Cognome', 'Nome', ...array_values($colonne), ...($modulo->istruttoria ? ['Stato', 'Nota interna'] : [])]), ';', escape: '');
            foreach ($modulo->risposte()->with(['socio' => fn ($q) => $q->withTrashed()])->lazyById(200) as $risposta) {
                fputcsv($out, CellaSicura::riga([
                    $risposta->created_at?->timezone('Europe/Rome')->format('d/m/Y H:i'), $risposta->socio?->numero_socio, $risposta->socio?->cognome, $risposta->socio?->nome,
                    ...array_map($risposta->testo(...), array_keys($colonne)),
                    ...($modulo->istruttoria ? [RispostaModulo::STATI[$risposta->stato] ?? $risposta->stato, $risposta->nota_interna] : []),
                ]), ';', escape: '');
            }
            fclose($out);
        }, Str::slug($modulo->titolo).'-risposte.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @return array<string, mixed> */
    private function valida(Request $request): array
    {
        $campi = array_filter((array) $request->input('campi', []), fn (mixed $c): bool => is_array($c) && filled($c['etichetta'] ?? null));
        usort($campi, fn (array $a, array $b): int => (int) ($a['ordine'] ?? 0) <=> (int) ($b['ordine'] ?? 0));
        $request->merge(['campi' => $campi]);

        $dati = $request->validate([
            'titolo' => ['required', 'string', 'max:150'],
            'descrizione' => ['nullable', 'string', 'max:5000'],
            'accesso' => ['required', Rule::in(array_keys(ModuloOnline::ACCESSI))],
            'pubblicato' => ['boolean'],
            'aperto_dal' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'aperto_al' => ['nullable', 'date_format:Y-m-d\TH:i', Rule::when($request->filled('aperto_dal'), ['after:aperto_dal'])],
            'limite' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'una_per_socio' => ['boolean'],
            'senza_socio' => ['boolean'],
            'istruttoria' => ['boolean'],
            'crea_attivita' => ['boolean'],
            'informativa' => ['required', 'string', 'max:5000'],
            'giorni_conservazione' => ['required', 'integer', 'min:1', 'max:3650'],
            'campi' => ['required', 'array', 'max:'.ModuloOnline::MASSIMO_CAMPI],
            'campi.*.id' => ['nullable', 'string', 'regex:/^c[a-z0-9]{8}$/', 'distinct'],
            'campi.*.etichetta' => ['required', 'string', 'max:255'],
            'campi.*.tipo' => ['required', Rule::in(array_keys(ModuloOnline::TIPI))],
            'campi.*.opzioni' => ['nullable', 'string', 'max:5000', 'required_if:campi.*.tipo,select'],
            'campi.*.aiuto' => ['nullable', 'string', 'max:255'],
        ], [
            'campi.required' => 'Aggiungi almeno una domanda.',
            'campi.*.opzioni.required_if' => 'Scrivi le scelte possibili, una per riga.',
        ], ['informativa' => 'informativa', 'giorni_conservazione' => 'giorni di conservazione', 'aperto_dal' => 'apertura', 'aperto_al' => 'chiusura', 'campi.*.etichetta' => 'domanda']);

        if ($request->boolean('senza_socio') && $request->boolean('una_per_socio')) {
            throw ValidationException::withMessages(['senza_socio' => 'Se le risposte non si collegano ai soci non si può sapere chi ha già risposto: togli una delle due spunte.']);
        }
        $tipi = array_count_values(array_column($dati['campi'], 'tipo'));
        if (($tipi['firma'] ?? 0) > 1 || ($tipi['file'] ?? 0) > ModuloOnline::MASSIMO_FILE) {
            throw ValidationException::withMessages(['campi' => 'Un modulo può avere una firma e fino a '.ModuloOnline::MASSIMO_FILE.' file.']);
        }

        $dati['campi'] = array_map(fn (array $campo, array $inviato): array => [
            'id' => $campo['id'] ?? 'c'.Str::lower(Str::random(8)),
            'etichetta' => $campo['etichetta'],
            'tipo' => $campo['tipo'],
            'opzioni' => $campo['tipo'] === 'select' ? RegoleCampo::opzioni($campo['opzioni'] ?? null) : [],
            'obbligatorio' => filter_var($inviato['obbligatorio'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'aiuto' => $campo['aiuto'] ?? null,
        ], $dati['campi'], $campi);
        foreach (['pubblicato', 'una_per_socio', 'crea_attivita', 'senza_socio', 'istruttoria'] as $scelta) {
            $dati[$scelta] = $request->boolean($scelta);
        }

        return $dati;
    }
}
