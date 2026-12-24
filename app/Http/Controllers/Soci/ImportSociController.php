<?php

namespace App\Http\Controllers\Soci;

use App\Http\Controllers\Controller;
use App\Http\Requests\Soci\ImportSociRequest;
use App\Imports\IntestazioneSociImport;
use App\Imports\SociImport;
use App\Models\Associazione;
use App\Models\CampoPersonalizzato;
use App\Models\Importazione;
use App\Models\Socio;
use App\Services\Importazioni\ImportSociABlocchi;
use App\Services\Soci\IntestazioniImportSoci;
use App\Services\Soci\NumeroProgressivoService;
use App\Services\Soci\SocioActivityLogger;
use Closure;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Import soci da Excel/CSV (miglioramento 12) a passi, sul modello
 * dell'import di aggiornamento di AnagraficaPro:
 *
 * 1. POST /soci/import: il file viene parcheggiato su disco, si legge la
 *    sola riga di intestazione e si mostra la pagina di mappatura con una
 *    select per colonna già preselezionata (sinonimi IT/EN);
 * 2. POST /soci/import/anteprima: si valida la mappatura e si mostra
 *    l'anteprima (SociImport::valuta, nessuna scrittura);
 * 3. POST /soci/import/conferma: import reale con la stessa valutazione
 *    dell'anteprima, a blocchi (#57): il file passa dalla sessione a
 *    un'Importazione "in corso" e la conferma fa il primo blocco. Un file
 *    che sta in un blocco finisce subito come prima; uno più lungo prosegue
 *    dalla pagina di avanzamento, che chiama un passo alla volta e
 *    riprende da dove era arrivata se viene ricaricata.
 *
 * Il file in attesa è legato alla sessione da un token con scadenza.
 * L'anteprima valuta al massimo ANTEPRIMA_MAX_RIGHE righe, per restare nei
 * limiti di memoria e tempo di una richiesta: le altre si controllano
 * durante l'import, con le stesse regole.
 */
class ImportSociController extends Controller
{
    use AuthorizesRequests;

    private const DISK = 'local';

    private const CARTELLA = 'soci/import';

    private const SESSION_KEY = 'soci_import';

    /** Minuti di validità del file caricato in attesa di conferma. */
    private const SCADENZA_MINUTI = 60;

    /** Righe mostrate nella tabella dell'anteprima. */
    public const ANTEPRIMA_RIGHE = 10;

    /** Righe valutate dall'anteprima (i totali valgono per queste). */
    public const ANTEPRIMA_MAX_RIGHE = 1000;

    /** Presentazione delle azioni per riga (badge e totali dell'anteprima). */
    private const AZIONI = [
        SociImport::AZIONE_CREA => ['badge' => 'Nuovo socio', 'totale' => 'Soci da creare', 'colore' => 'success'],
        SociImport::AZIONE_AGGIORNA => ['badge' => 'Aggiorna', 'totale' => 'Soci da aggiornare', 'colore' => 'primary'],
        SociImport::AZIONE_INVARIATO => ['badge' => 'Invariato', 'totale' => 'Righe già allineate', 'colore' => 'secondary'],
        SociImport::AZIONE_SCARTA => ['badge' => 'Scartata', 'totale' => 'Righe scartate', 'colore' => 'danger'],
    ];

    public function __construct(private readonly IntestazioniImportSoci $intestazioni) {}

    public function import(): View
    {
        $this->authorize('create', Socio::class);

        return view('soci.import', [
            'campi' => IntestazioniImportSoci::CAMPI,
        ]);
    }

    /**
     * Passo 1: upload del file e pagina di mappatura delle colonne.
     */
    public function store(ImportSociRequest $request): View|RedirectResponse
    {
        $this->authorize('create', Socio::class);

        // Il lettore si sceglie dal CONTENUTO del file, non dall'estensione
        // indicata dal client (un CSV rinominato .xlsx o viceversa)
        $file = $request->file('file');
        $estensione = strtolower((string) $file->guessExtension());
        $tipo = match ($estensione) {
            'xlsx', 'zip' => ExcelFormat::XLSX,
            'xls' => ExcelFormat::XLS,
            'csv', 'txt' => ExcelFormat::CSV,
            default => null,
        };

        if ($tipo === null) {
            return redirect()
                ->route('soci.import')
                ->withErrors(['file' => 'Formato del file non riconosciuto: carica un file Excel (xlsx, xls) o CSV.']);
        }

        $associazione = Associazione::findOrFail(Socio::currentAssociazioneId());

        $this->scartaInAttesa();

        $token = (string) Str::uuid();
        $percorso = $file->storeAs(self::CARTELLA, $token.'.'.strtolower($tipo), self::DISK);

        $intestazioni = $this->leggiIntestazioni($percorso, $tipo);

        if ($intestazioni === []) {
            Storage::disk(self::DISK)->delete($percorso);

            return redirect()
                ->route('soci.import')
                ->withErrors(['file' => 'Il file non contiene una riga di intestazione.']);
        }

        $pending = [
            'token' => $token,
            'percorso' => $percorso,
            'tipo' => $tipo,
            'associazione_id' => $associazione->id,
            'nome_file' => $file->getClientOriginalName(),
            'intestazioni' => $intestazioni,
            'scade_il' => now()->addMinutes(self::SCADENZA_MINUTI)->getTimestamp(),
        ];
        session()->put(self::SESSION_KEY, $pending);

        $campiPersonalizzati = $this->campiPersonalizzati($associazione);

        return $this->paginaMappatura(
            $pending,
            $this->intestazioni->suggerisci($intestazioni, $campiPersonalizzati),
            $campiPersonalizzati,
        );
    }

    /**
     * Passo 2: validazione della mappatura e anteprima (nessuna scrittura).
     * Tutte le righe vengono valutate: in pagina le prime ANTEPRIMA_RIGHE,
     * i totali per azione valgono per l'intero file.
     */
    public function anteprima(Request $request): View|RedirectResponse
    {
        $this->authorize('create', Socio::class);

        $request->validate([
            'token' => ['required', 'uuid'],
            'mappatura' => ['nullable', 'array'],
            'mappatura.*' => ['nullable', 'string', 'max:50'],
        ]);

        $associazione = Associazione::findOrFail(Socio::currentAssociazioneId());
        $pending = $this->inAttesa($request->input('token'), $associazione);

        if ($pending === null) {
            return $this->tokenNonValido();
        }

        $campiPersonalizzati = $this->campiPersonalizzati($associazione);
        $mappatura = $this->mappaturaDaRichiesta($request, $pending['intestazioni']);
        $errori = $this->validaMappatura($mappatura, $campiPersonalizzati);

        if ($errori !== []) {
            return $this->paginaMappatura($pending, $mappatura, $campiPersonalizzati, $errori);
        }

        $pending['mappatura'] = $mappatura;
        session()->put(self::SESSION_KEY, $pending);

        $import = $this->nuovoImport($associazione, $mappatura);
        // Una riga in più del massimo per sapere se il file prosegue
        $valutate = $import->valuta($this->leggiRighe($import->limitaRighe(2, self::ANTEPRIMA_MAX_RIGHE + 1), $pending));
        $parziale = count($valutate) > self::ANTEPRIMA_MAX_RIGHE;
        $valutate = array_slice($valutate, 0, self::ANTEPRIMA_MAX_RIGHE);

        $totali = array_fill_keys(SociImport::AZIONI, 0);
        foreach ($valutate as $riga) {
            $totali[$riga['azione']]++;
        }

        $colonne = [];
        foreach ($mappatura as $campo) {
            if ($campo !== null) {
                $colonne[$campo] = $this->etichetta($campo, $campiPersonalizzati);
            }
        }

        return view('soci.import-anteprima', [
            'token' => $pending['token'],
            'nomeFile' => $pending['nome_file'],
            'righe' => array_slice($valutate, 0, self::ANTEPRIMA_RIGHE),
            'righeLette' => count($valutate),
            'parziale' => $parziale,
            'totali' => $totali,
            'totaleDaScrivere' => $totali[SociImport::AZIONE_CREA] + $totali[SociImport::AZIONE_AGGIORNA],
            'colonne' => $colonne,
            'azioni' => self::AZIONI,
        ]);
    }

    /**
     * Passo 3: import reale del file dell'anteprima confermata, a blocchi.
     */
    public function conferma(Request $request, ImportSociABlocchi $blocchi): RedirectResponse
    {
        $this->authorize('create', Socio::class);

        $request->validate(['token' => ['required', 'uuid']]);

        $associazione = Associazione::findOrFail(Socio::currentAssociazioneId());
        $pending = $this->inAttesa($request->input('token'), $associazione);

        if ($pending === null || ! is_array($pending['mappatura'] ?? null)) {
            return $this->tokenNonValido();
        }

        // Il token si consuma una volta sola, in modo atomico: due conferme
        // concorrenti (doppio clic, due schede) leggono entrambe la sessione
        // prima che venga svuotata, ma solo la prima avvia l'import
        $chiaveConferma = 'soci_import_conferma:'.$pending['token'];
        if (! Cache::add($chiaveConferma, true, now()->addMinutes(self::SCADENZA_MINUTI))) {
            session()->forget(self::SESSION_KEY);

            return redirect()
                ->route('importazioni.index')
                ->with('warning', 'Questo file è già stato confermato: trovi l\'import nello storico delle importazioni.');
        }

        // Il file ora appartiene all'importazione: la sessione non lo cancella più
        try {
            $importazione = $blocchi->avvia($associazione, $pending);
        } catch (\Throwable $e) {
            // Import non avviato: la conferma si può ripetere
            Cache::forget($chiaveConferma);

            throw $e;
        }
        session()->forget(self::SESSION_KEY);

        // Il primo blocco subito. Se era pieno ma la stima dice che il file
        // è finito (esattamente RIGHE_PER_BLOCCO righe), un secondo passo
        // a vuoto lo chiude senza passare dalla pagina di avanzamento
        $errori = [];
        $avvisi = [];
        $passi = 0;
        do {
            [$importazione, $import] = $blocchi->passo($importazione, $this->puoModificare());
            array_push($errori, ...($import->errori ?? []));
            array_push($avvisi, ...($import->avvisi ?? []));
            $passi++;
            $altreRighe = $importazione->righe_totali === null || $importazione->riga_successiva <= $importazione->righe_totali;
        } while ($importazione->inCorso() && ! $altreRighe && $passi < 2);

        if ($importazione->inCorso()) {
            return redirect()
                ->route('soci.import.avanzamento', $importazione)
                ->with('message', 'Il file è lungo: lo importo a blocchi. Lascia aperta questa pagina fino alla fine; se la chiudi, puoi riprendere dallo storico delle importazioni.');
        }

        return redirect()
            ->route('soci.import')
            ->with('import_report', [
                'creati' => $importazione->create,
                'aggiornati' => $importazione->aggiornate,
                'invariati' => $importazione->invariate,
                'errori' => array_map(fn (array $errore) => ['riga' => $errore['riga'], 'errori' => $errore['errori']], $errori),
                // Dati diversi da quelli del codice fiscale (#59), non bloccanti
                'avvisi' => $avvisi,
            ])
            ->with('importazione_id', $importazione->id)
            ->with(
                $importazione->scartate === 0 ? 'success' : 'warning',
                $this->messaggioFinale($importazione),
            );
    }

    /**
     * Pagina di avanzamento di un import a blocchi: la barra chiama un passo
     * alla volta; ricaricandola si riprende dalla riga a cui era arrivato.
     */
    public function avanzamento(Importazione $importazione): View|RedirectResponse
    {
        $this->autorizzaImportazione($importazione);

        if (! $importazione->inCorso()) {
            return redirect()->route('importazioni.show', $importazione);
        }

        return view('soci.import-avanzamento', ['importazione' => $importazione]);
    }

    /**
     * Un blocco dell'import. In JSON per la barra di avanzamento; senza
     * JavaScript il pulsante "Continua" torna alla pagina di avanzamento.
     */
    public function passo(Request $request, Importazione $importazione, ImportSociABlocchi $blocchi): JsonResponse|RedirectResponse
    {
        $this->autorizzaImportazione($importazione);

        [$importazione] = $blocchi->passo($importazione, $this->puoModificare());

        if ($request->expectsJson()) {
            return response()->json([
                'stato' => $importazione->stato,
                'completata' => ! $importazione->inCorso(),
                'percentuale' => $importazione->percentuale(),
                'riga_successiva' => $importazione->riga_successiva,
                'righe_totali' => $importazione->righe_totali,
                'righe_lette' => $importazione->righe_lette,
                'create' => $importazione->create,
                'aggiornate' => $importazione->aggiornate,
                'invariate' => $importazione->invariate,
                'scartate' => $importazione->scartate,
                'messaggio' => $importazione->inCorso() ? null : $this->messaggioFinale($importazione),
                'url_dettaglio' => route('importazioni.show', $importazione),
            ]);
        }

        if ($importazione->inCorso()) {
            return redirect()->route('soci.import.avanzamento', $importazione);
        }

        return redirect()
            ->route('importazioni.show', $importazione)
            ->with($importazione->scartate === 0 ? 'success' : 'warning', $this->messaggioFinale($importazione));
    }

    /**
     * Ferma un import a blocchi: quello già importato resta.
     */
    public function interrompi(Importazione $importazione, ImportSociABlocchi $blocchi): RedirectResponse
    {
        $this->autorizzaImportazione($importazione);

        $importazione = $blocchi->interrompi($importazione);

        return redirect()
            ->route('importazioni.show', $importazione)
            ->with('warning', sprintf(
                'Import interrotto: %d soci creati, %d aggiornati, %d righe scartate fino a qui. Il file caricato è stato cancellato.',
                $importazione->create, $importazione->aggiornate, $importazione->scartate,
            ));
    }

    /**
     * Solo chi ha avviato l'import a blocchi lo porta avanti: è il suo file,
     * con i suoi permessi sui soci. Le importazioni di altri rispondono 404,
     * come quelle di un'altra associazione (global scope del tenant).
     */
    private function autorizzaImportazione(Importazione $importazione): void
    {
        $this->authorize('create', Socio::class);

        abort_unless(
            $importazione->tipo === Importazione::TIPO_SOCI && $importazione->utente_id !== null && $importazione->utente_id === auth()->id(),
            404,
        );
    }

    private function messaggioFinale(Importazione $importazione): string
    {
        return sprintf(
            'Import completato: %d soci creati, %d aggiornati, %d invariati, %d righe scartate.',
            $importazione->create, $importazione->aggiornate, $importazione->invariate, $importazione->scartate,
        );
    }

    private function tokenNonValido(): RedirectResponse
    {
        return redirect()
            ->route('soci.import')
            ->with('error', 'Il file caricato non è più disponibile o è scaduto: caricalo di nuovo.');
    }

    /**
     * @param  array<int, string|null>  $mappatura
     */
    private function nuovoImport(Associazione $associazione, array $mappatura): SociImport
    {
        return new SociImport(
            $associazione,
            app(NumeroProgressivoService::class),
            app(SocioActivityLogger::class),
            $mappatura,
            puoModificare: $this->puoModificare(),
        );
    }

    /**
     * L'import aggiorna anche i soci esistenti: serve il permesso di
     * modifica sul singolo socio, non solo quello di creazione.
     *
     * @return Closure(Socio): bool
     */
    private function puoModificare(): Closure
    {
        return fn (Socio $socio): bool => Gate::allows('update', $socio);
    }

    /**
     * Righe del primo foglio dalla riga 2, senza eseguire l'import.
     *
     * @param  array<string, mixed>  $pending
     * @return Collection<int, mixed>
     */
    private function leggiRighe(SociImport $import, array $pending): Collection
    {
        return Excel::toCollection($import, $pending['percorso'], self::DISK, $pending['tipo'])->first() ?? collect();
    }

    /**
     * @param  array<string, mixed>  $pending
     * @param  array<int, string|null>  $mappatura
     * @param  Collection<int, CampoPersonalizzato>  $campiPersonalizzati
     * @param  list<string>  $errori
     */
    private function paginaMappatura(array $pending, array $mappatura, Collection $campiPersonalizzati, array $errori = []): View
    {
        return view('soci.import-mappatura', [
            'token' => $pending['token'],
            'nomeFile' => $pending['nome_file'],
            'intestazioni' => $pending['intestazioni'],
            'mappatura' => $mappatura,
            'campi' => IntestazioniImportSoci::CAMPI,
            'campiObbligatori' => IntestazioniImportSoci::CAMPI_OBBLIGATORI,
            'campiPersonalizzati' => $campiPersonalizzati,
            'erroriMappatura' => $errori,
        ]);
    }

    /**
     * @param  array<int, string>  $intestazioni
     * @return array<int, string|null>
     */
    private function mappaturaDaRichiesta(Request $request, array $intestazioni): array
    {
        $richiesta = (array) $request->input('mappatura', []);
        $mappatura = [];

        foreach (array_keys($intestazioni) as $indice) {
            $valore = $richiesta[$indice] ?? null;
            $mappatura[$indice] = is_string($valore) && $valore !== '' ? $valore : null;
        }

        return $mappatura;
    }

    /**
     * Campi ammessi, nessun campo su due colonne, campi obbligatori presenti.
     *
     * @param  array<int, string|null>  $mappatura
     * @param  Collection<int, CampoPersonalizzato>  $campiPersonalizzati
     * @return list<string>
     */
    private function validaMappatura(array $mappatura, Collection $campiPersonalizzati): array
    {
        $ammessi = array_keys(IntestazioniImportSoci::CAMPI);
        foreach ($campiPersonalizzati as $campo) {
            $ammessi[] = IntestazioniImportSoci::PREFISSO_CAMPO_PERSONALIZZATO.$campo->id;
        }

        $errori = [];
        $usati = array_values(array_filter($mappatura, fn ($campo) => $campo !== null));

        foreach (array_unique(array_diff($usati, $ammessi)) as $campo) {
            $errori[] = "Campo non ammesso nella mappatura: {$campo}.";
        }

        foreach (array_unique(array_diff_assoc($usati, array_unique($usati))) as $campo) {
            $errori[] = 'Il campo «'.$this->etichetta($campo, $campiPersonalizzati).'» è assegnato a più colonne.';
        }

        foreach (IntestazioniImportSoci::CAMPI_OBBLIGATORI as $campo) {
            if (! in_array($campo, $usati, true)) {
                $errori[] = 'Manca la colonna per il campo obbligatorio «'.IntestazioniImportSoci::CAMPI[$campo].'».';
            }
        }
        if (array_intersect(IntestazioniImportSoci::CAMPI_IDENTIFICATIVI, $usati) === []) {
            $errori[] = 'Serve almeno una colonna tra «'.implode('», «', array_map(fn (string $campo): string => IntestazioniImportSoci::CAMPI[$campo], IntestazioniImportSoci::CAMPI_IDENTIFICATIVI)).'».';
        }

        return $errori;
    }

    /**
     * @param  Collection<int, CampoPersonalizzato>  $campiPersonalizzati
     */
    private function etichetta(string $campo, Collection $campiPersonalizzati): string
    {
        if (isset(IntestazioniImportSoci::CAMPI[$campo])) {
            return IntestazioniImportSoci::CAMPI[$campo];
        }

        $id = Str::after($campo, IntestazioniImportSoci::PREFISSO_CAMPO_PERSONALIZZATO);

        return $campiPersonalizzati->firstWhere('id', $id)->nome_campo ?? $campo;
    }

    /**
     * @return array<int, string>
     */
    private function leggiIntestazioni(string $percorso, string $tipo): array
    {
        $righe = Excel::toArray(new IntestazioneSociImport, $percorso, self::DISK, $tipo)[0] ?? [];
        $intestazioni = array_map(fn ($cella) => trim((string) $cella), $righe[0] ?? []);

        // Colonne vuote in coda (celle formattate ma senza intestazione)
        while ($intestazioni !== [] && end($intestazioni) === '') {
            array_pop($intestazioni);
        }

        return $intestazioni;
    }

    /**
     * @return Collection<int, CampoPersonalizzato>
     */
    private function campiPersonalizzati(Associazione $associazione): Collection
    {
        return CampoPersonalizzato::allTenants()
            ->where('associazione_id', $associazione->id)
            ->orderBy('ordine')
            ->orderBy('nome_campo')
            ->get();
    }

    /**
     * Import in attesa per il token, se ancora valido per questa associazione.
     *
     * @return array<string, mixed>|null
     */
    private function inAttesa(string $token, Associazione $associazione): ?array
    {
        $pending = session(self::SESSION_KEY);

        if (
            ! is_array($pending)
            || ! hash_equals((string) ($pending['token'] ?? ''), $token)
            || ($pending['associazione_id'] ?? null) !== $associazione->id
        ) {
            return null;
        }

        if (($pending['scade_il'] ?? 0) < now()->getTimestamp()
            || ! Storage::disk(self::DISK)->exists($pending['percorso'] ?? '')) {
            $this->scartaInAttesa();

            return null;
        }

        return $pending;
    }

    /**
     * Cancella il file in attesa (se c'è) e lo stato in sessione.
     */
    private function scartaInAttesa(): void
    {
        $pending = session()->pull(self::SESSION_KEY);

        if (is_array($pending) && filled($pending['percorso'] ?? null)) {
            Storage::disk(self::DISK)->delete($pending['percorso']);
        }
    }
}
